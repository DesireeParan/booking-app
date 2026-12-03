<?php

namespace App\Notifications\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hands a notification's "already sent" claim back when the send gives up.
 *
 * ## The problem this solves
 *
 * Every message in this application that must not be sent twice is guarded by
 * a claim: a column set with a conditional UPDATE *before* the notification is
 * queued, so that a second attempt matches zero rows and sends nothing (see
 * App\Listeners\NotifyMemberOfReadyHold and the scheduled commands).
 *
 * Claiming first makes a duplicate impossible, and in exchange it makes a
 * **miss** possible: if the send then fails for good, the column still says
 * sent and nothing will ever try again. For a reminder that is a shrug. For
 * "your reserved book is ready to collect" it is not, because the hold clock
 * (`expires_at`) is already running against a member who was never told. They
 * lose the book AND, under the rule in docs/business-rules.md, their place in
 * the queue — silently, with nothing in the application to show it happened.
 *
 * ## What this does
 *
 * Laravel's SendQueuedNotifications job calls `failed()` on the notification
 * when the job exhausts its attempts. This trait implements that: the claim is
 * set back to null, so the next run of whatever claims it is free to try
 * again, and the member is told late instead of never.
 *
 * It fires only after the LAST attempt. The three retries in RetriesQuietly
 * happen first, so a mail server that is merely restarting is ridden out
 * without the claim moving at all.
 *
 * ## Why only the mail channel releases
 *
 * Laravel queues one job per channel, so `failed()` can be reached by the
 * `mail` job or the `database` job independently. Only mail releases, and the
 * channel is remembered by `shouldSend()` as the send begins.
 *
 * The database row is a record for a future in-app page; the email is the
 * thing that actually reaches a member who is not looking at the site. A
 * database write failing while the email went out is not a member who was
 * never told, and re-sending on that would put a second email in their inbox
 * to fix a row they cannot see. The reverse — mail failed, row written — IS a
 * member who was never told, and is exactly the case worth retrying, even
 * though the retry writes a second database row. A duplicate row on a page
 * nobody has built yet is a trivial cost next to a lost hold.
 *
 * ## What it still does not cover
 *
 * **A process killed outright.** `failed()` is itself code in the worker, so
 * SIGKILL, an OOM kill, a power cut or a container evicted mid-handler never
 * runs it. The claim stays set and that member is never told. The window is
 * small — between the claiming UPDATE and the job row being committed to the
 * queue — but it is not zero, and nothing here closes it. What would is a
 * reconciliation pass; see docs/business-rules.md.
 */
trait ReleasesItsClaim
{
    /**
     * The channel this instance is sending on, remembered as the send starts.
     *
     * Laravel clones the notification per channel and tells each clone which
     * channel it is for through shouldSend(); the notification has no other
     * way to know. Public rather than private so the clone the queue
     * serialises carries it.
     */
    public ?string $sendingChannel = null;

    /**
     * Remember the channel, and send on every one of them.
     *
     * This is a hook for observing, not for filtering: it always returns true.
     * `via()` decides which channels a notification uses.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $this->sendingChannel = $channel;

        return true;
    }

    /**
     * The send has given up for good: hand the claim back.
     *
     * Deliberately swallows its own failures. This runs inside the queue's
     * failure handling, and a throw here would replace a useful
     * "notification failed" record in `failed_jobs` with a confusing one
     * about the release. A release that did not happen leaves exactly the
     * state that existed before this trait, which is survivable; losing the
     * operator's only record of the original failure is not.
     */
    public function failed(Throwable $exception): void
    {
        if ($this->sendingChannel !== null && $this->sendingChannel !== 'mail') {
            return;
        }

        $claim = $this->claimToRelease();

        if ($claim === null) {
            return;
        }

        [$table, $column, $key] = $claim;
        $onlyWhere = $this->releaseOnlyWhere();

        try {
            DB::table($table)
                ->where('id', $key)
                ->when($onlyWhere !== [], fn ($query) => $query->where($onlyWhere))
                ->update([$column => null]);

            Log::warning('Released a notification claim after the send failed for good.', [
                'notification' => static::class,
                'table' => $table,
                'column' => $column,
                'id' => $key,
                'exception' => $exception->getMessage(),
            ]);
        } catch (Throwable $releaseFailure) {
            Log::error('Could not release a notification claim.', [
                'notification' => static::class,
                'table' => $table,
                'column' => $column,
                'id' => $key,
                'exception' => $releaseFailure,
            ]);
        }
    }

    /**
     * Which claim this notification holds: the table, the column to null, and
     * the row's id. Null when there is nothing to release.
     *
     * @return array{0: string, 1: string, 2: int|string}|null
     */
    abstract protected function claimToRelease(): ?array;

    /**
     * Extra conditions the row must still meet for the claim to be released.
     *
     * A claim is only worth handing back while the thing it guards still
     * wants sending. A hold that has since expired, or a loan that has since
     * come back, has nothing left to tell the member about, and clearing its
     * column would arm a message about something that is over. Empty by
     * default: release on the id alone.
     *
     * @return array<string, mixed>
     */
    protected function releaseOnlyWhere(): array
    {
        return [];
    }
}
