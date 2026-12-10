<?php

namespace App\Console\Commands;

use App\Actions\ExpireHold;
use App\Exceptions\HoldNotExpirable;
use App\Models\Reservation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lets every hold that has run out lapse, and passes its copy on.
 *
 * The scheduled half of the expiry rule. ExpireHold decides what happens to
 * one reservation; this finds the ones that have lapsed and drives it over
 * each of them. It holds no rule of its own: which reservations are due is
 * ExpireHold::lapsedBy(), so the query that selects a row and the check that
 * row then has to pass are written once and cannot disagree.
 */
class ExpireHolds extends Command
{
    /**
     * @var string
     */
    protected $signature = 'library:expire-holds';

    /**
     * @var string
     */
    protected $description = 'Expire ready reservations whose hold period has run out and pass each copy to the next member in line';

    /**
     * Expire each lapsed hold, one at a time.
     *
     * Three things are deliberate here.
     *
     * **Each reservation is its own transaction.** ExpireHold opens one per
     * call, and this opens none around the loop. A hundred lapsed holds are a
     * hundred short transactions rather than one long one, so the row locks
     * each takes are held for as little time as possible and the desk is never
     * blocked behind a nightly batch. It also means a failure part-way through
     * keeps every expiry already committed.
     *
     * **One failure does not stop the rest.** Each call is wrapped, the
     * reservation is counted as failed, and the loop moves on. A single bad
     * row must not leave the other ninety-nine members stuck behind holds
     * nobody is collecting, which is the very problem this command exists to
     * fix.
     *
     * **Running it twice is safe.** The ids are collected first and each
     * reservation is re-read under a lock inside ExpireHold, which refuses
     * anything no longer `ready`. A second run therefore finds the holds the
     * first run expired and skips them: they fail the status check before any
     * copy is touched, so nothing is released twice. Skips are counted apart
     * from real failures, so a clean repeat run is visibly clean.
     */
    public function handle(ExpireHold $expireHold): int
    {
        // The ids are read once, up front, rather than the loop re-running the
        // query. Expiring a hold promotes the next member, which writes a
        // fresh `ready` row with a new expires_at; a query re-run mid-loop
        // would be reading a queue this command is itself changing.
        $lapsed = $expireHold->lapsedBy(now())->pluck('id');

        $expired = 0;
        $promoted = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($lapsed as $id) {
            $reservation = Reservation::query()->whereKey($id)->first();

            // Gone between the select and now. Nothing to expire, and nothing
            // wrong either.
            if ($reservation === null) {
                $skipped++;

                continue;
            }

            try {
                $promotedMember = $expireHold->handle($reservation);

                $expired++;

                if ($promotedMember !== null) {
                    $promoted++;
                }
            } catch (HoldNotExpirable $refusal) {
                // A hold that is no longer `ready`, or not yet lapsed, is the
                // expected outcome of a repeat run or of a member collecting
                // the copy a moment ago. It is not a failure, and logging it
                // as one would make every second run look broken.
                $skipped++;
            } catch (Throwable $failure) {
                $failed++;

                Log::error('Could not expire a hold.', [
                    'reservation_id' => $id,
                    'exception' => $failure,
                ]);
            }
        }

        $summary = [
            'expired' => $expired,
            'promoted' => $promoted,
            'skipped' => $skipped,
            'failed' => $failed,
        ];

        Log::info('Expired uncollected holds.', $summary);

        $this->info(sprintf(
            'Expired %d hold(s): %d passed to the next member, %d skipped, %d failed.',
            $expired,
            $promoted,
            $skipped,
            $failed,
        ));

        // A failure is reported to whatever runs this (the scheduler, CI, an
        // operator) through the exit code, while the work that did succeed is
        // already committed.
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
