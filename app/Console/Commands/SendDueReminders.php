<?php

namespace App\Console\Commands;

use App\Models\Loan;
use App\Notifications\LoanDueSoonNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reminds members whose books fall due shortly.
 *
 * Which loans are "due soon" is Loan::scopeDueSoon(), not a date expression
 * written here, for the same reason the expiry command asks ExpireHold which
 * holds have lapsed: the rule belongs with the model that has to agree with
 * it everywhere else. The window is one whole library day,
 * `library.reminder_days_before` days ahead, read off the library calendar —
 * the same calendar that decides whether a loan is overdue and what a day
 * late costs.
 *
 * **Running it twice sends one reminder.** Each loan is claimed with a
 * conditional UPDATE before anything is sent:
 *
 *     update loans set due_reminder_sent_at = now()
 *      where id = ? and due_reminder_sent_at is null
 *
 * The database decides who wins. A second run — or a second worker running
 * concurrently — finds the column already set, the UPDATE matches zero rows,
 * and that loan is skipped before a notification is built. A read-then-write
 * ("has this loan a reminder row?") would leave a gap between the two that
 * both runs could pass through; this has no gap, because it is one statement.
 *
 * What it does **not** protect against is a send that never arrives: a
 * process that dies after the claim, or a job that exhausts its retries. The
 * column says sent, and that member silently gets no reminder.
 *
 * Unlike the ready-to-collect message and the overdue notice, this claim is
 * **not** handed back when the send fails. Nothing runs down against a member
 * who misses a due-soon reminder — no clock, no queue place, no money, and
 * the book is not even due yet — and releasing it would achieve nothing
 * mechanically besides, because by the next daily run the loan is due today
 * rather than tomorrow and no longer matches. The reasoning is set out in
 * full on App\Notifications\LoanDueSoonNotification and in
 * docs/business-rules.md.
 */
class SendDueReminders extends Command
{
    /**
     * @var string
     */
    protected $signature = 'library:send-due-reminders';

    /**
     * @var string
     */
    protected $description = 'Remind members whose loans fall due shortly, once per loan';

    /**
     * Claim each due-soon loan and remind its member.
     *
     * One failure does not stop the batch, for the reason ExpireHolds gives:
     * a single bad row must not cost the other members their reminder. A loan
     * whose notification throws keeps its claim rather than having it undone,
     * so it is not retried on the next run; a reminder worth chasing is
     * chased through `failed_jobs`, which is where a queued notification's
     * failures already go, rather than by re-sending from here on a schedule
     * that might then send it twice.
     */
    public function handle(): int
    {
        // The ids are read up front rather than the loop re-running the query,
        // as in ExpireHolds: this command writes to the very column its own
        // query filters on, and a cursor over a changing result set is a
        // source of skipped rows.
        $dueSoon = Loan::query()
            ->dueSoon()
            ->whereNull('due_reminder_sent_at')
            ->orderBy('id')
            ->pluck('id');

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($dueSoon as $id) {
            // The claim. Zero rows means somebody else — another run, another
            // worker — got there first, and nothing is sent.
            $claimed = DB::table('loans')
                ->where('id', $id)
                ->whereNull('due_reminder_sent_at')
                ->update(['due_reminder_sent_at' => now()]);

            if ($claimed === 0) {
                $skipped++;

                continue;
            }

            try {
                $loan = Loan::query()
                    ->with(['user', 'bookCopy.book'])
                    ->whereKey($id)
                    ->first();

                // Gone between the select and now, or orphaned from its
                // member. Nothing to send and nothing wrong.
                if ($loan?->user === null) {
                    $skipped++;

                    continue;
                }

                $loan->user->notify(new LoanDueSoonNotification($loan));

                $sent++;
            } catch (Throwable $failure) {
                $failed++;

                Log::error('Could not send a due-soon reminder.', [
                    'loan_id' => $id,
                    'exception' => $failure,
                ]);
            }
        }

        $summary = ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];

        Log::info('Sent due-soon reminders.', $summary);

        $this->info(sprintf(
            'Reminded %d member(s): %d skipped, %d failed.',
            $sent,
            $skipped,
            $failed,
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
