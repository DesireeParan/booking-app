<?php

namespace App\Console\Commands;

use App\Models\Loan;
use App\Notifications\OverdueNoticeNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells members their overdue books are overdue, and what they have cost.
 *
 * Which loans are overdue is Loan::scopeOverdue(), the one definition the
 * badge, the renewal refusal, the borrow refusal and the fine all use. This
 * command adds no date arithmetic of its own: a notice goes to exactly the
 * loans the rest of the application already calls overdue.
 *
 * **Notices repeat.** A member is told the day a loan goes overdue and again
 * every `library.overdue_notice_interval_days` it is still out. The argument
 * for repeating rather than sending once is in docs/business-rules.md,
 * "Overdue notices"; in short, the fine is still growing, so a single notice
 * that is missed costs the member real money for weeks, which is not a
 * position a librarian could defend to them.
 *
 * **Running it twice in one day sends one notice.** `overdue_notice_sent_at`
 * holds when the last one went out, and the claim is a conditional UPDATE:
 *
 *     update loans set overdue_notice_sent_at = now()
 *      where id = ? and (overdue_notice_sent_at is null
 *                        or overdue_notice_sent_at <= <interval ago>)
 *
 * The database arbitrates, so a second run on the same day matches zero rows
 * and sends nothing, and two workers racing cannot both win. Unlike the
 * due-soon reminder the column is rewritten each time rather than set once,
 * because here it is the clock the interval is measured from.
 *
 * **A send that fails for good hands the claim back.** This is a message
 * about money that is still accruing, so a member who does not hear keeps
 * paying. OverdueNoticeNotification clears `overdue_notice_sent_at` from the
 * job's failed() method, which puts the loan back in tomorrow's batch rather
 * than making it wait out the full interval from a notice that never arrived.
 * A failed send costs the member a day, not three.
 *
 * What remains uncovered is a worker killed outright: failed() is code in
 * that worker, so SIGKILL or an OOM kill between the claim and the queued job
 * runs neither. Here the cost is one notice and the next interval picks it
 * up anyway, which is part of why repeating is the safer design.
 */
class SendOverdueNotices extends Command
{
    /**
     * @var string
     */
    protected $signature = 'library:send-overdue-notices';

    /**
     * @var string
     */
    protected $description = 'Notify members of overdue loans, with the fine so far, repeating at the configured interval';

    /**
     * Claim each overdue loan that is due a notice and send it.
     */
    public function handle(): int
    {
        $sendableSince = $this->lastSendThatStillCounts();

        $due = Loan::query()
            ->overdue()
            ->where(function ($query) use ($sendableSince): void {
                $query->whereNull('overdue_notice_sent_at')
                    ->orWhere('overdue_notice_sent_at', '<=', $sendableSince);
            })
            ->orderBy('id')
            ->pluck('id');

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($due as $id) {
            $claimed = DB::table('loans')
                ->where('id', $id)
                ->where(function ($query) use ($sendableSince): void {
                    $query->whereNull('overdue_notice_sent_at')
                        ->orWhere('overdue_notice_sent_at', '<=', $sendableSince);
                })
                ->update(['overdue_notice_sent_at' => now()]);

            if ($claimed === 0) {
                $skipped++;

                continue;
            }

            try {
                $loan = Loan::query()
                    ->with(['user', 'bookCopy.book'])
                    ->whereKey($id)
                    ->first();

                if ($loan?->user === null) {
                    $skipped++;

                    continue;
                }

                $loan->user->notify(new OverdueNoticeNotification($loan));

                $sent++;
            } catch (Throwable $failure) {
                $failed++;

                Log::error('Could not send an overdue notice.', [
                    'loan_id' => $id,
                    'exception' => $failure,
                ]);
            }
        }

        $summary = ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];

        Log::info('Sent overdue notices.', $summary);

        $this->info(sprintf(
            'Notified %d member(s) of an overdue book: %d skipped, %d failed.',
            $sent,
            $skipped,
            $failed,
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The newest "last sent" that still leaves a loan due another notice.
     *
     * A loan last notified at or before this moment has waited out the
     * interval; one notified after it has not. The interval is counted in
     * whole days back from now rather than between library-clock calendar
     * days, because this is a gap between two sends rather than a deadline a
     * member is judged against — and the command runs at a fixed time each
     * day, so "three days ago" and "three library days ago" name the same
     * run either way. Subtracting a few seconds of slack keeps a run that
     * starts a moment early (scheduler jitter, a slow previous command) from
     * skipping a notice for a whole further interval.
     */
    private function lastSendThatStillCounts(): Carbon
    {
        return Carbon::now()
            ->subDays((int) config('library.overdue_notice_interval_days'))
            ->addMinutes(5);
    }
}
