<?php

namespace App\Notifications\Concerns;

/**
 * The retry policy every notification in this application shares.
 *
 * **A notification must never undo the thing it is announcing.** The loan is
 * made, the hold is promoted, the copy has physically moved; an email is a
 * message about that, not part of it. Two things keep the two apart:
 *
 * - The events that trigger these are deferred until their transaction commits
 *   (Illuminate\Contracts\Events\ShouldDispatchAfterCommit), so a notification
 *   is only ever queued for work that is already permanent.
 * - The notification is queued, so it is sent in a worker, in its own process,
 *   long after the request or the scheduled command has finished. A throwing
 *   job fails its own job row and nothing else: there is no transaction left
 *   to roll back.
 *
 * So the retries below are about getting the message through, never about the
 * business record. A hold whose email bounced is still a hold.
 *
 * Three attempts, 1 then 5 then 15 minutes apart. The failures worth retrying
 * for are brief ones — a mail server restarting, a DNS blip, a rate limit —
 * and 21 minutes of spacing covers those while still delivering a
 * "ready to collect" email the same morning it was queued, which matters when
 * the hold it announces only lasts three days. A permanently bad address
 * fails three times quickly and lands in `failed_jobs`, where
 * `php artisan queue:failed` shows it; see docs/queues-and-mail.md.
 */
trait RetriesQuietly
{
    /**
     * How many times the queued notification is attempted.
     */
    public int $tries = 3;

    /**
     * Seconds to wait before each retry.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }
}
