<?php

namespace App\Listeners;

use App\Events\ReservationReady;
use App\Models\Reservation;
use App\Notifications\ReservationReadyNotification;
use Illuminate\Support\Facades\DB;

/**
 * Sends the "your book is ready to collect" message when a member is promoted,
 * and sends it **at most once per promotion**.
 *
 * The listener itself is not queued and does nothing slow: it only hands the
 * notification to the queue, which is where the actual sending happens
 * (ReservationReadyNotification implements ShouldQueue). Queueing the listener
 * as well would put a job on the queue whose only job is to queue another job.
 *
 * It is discovered by type-hint — Laravel resolves listeners in app/Listeners
 * from the event class in handle() — so there is nothing to register.
 *
 * ## Why it claims a column before sending
 *
 * `notified_at` was being written by PromoteNextReservation and read by
 * nobody, which made it a record of a promotion wearing the name of a
 * message. It now means what it says: **the moment this member was told**,
 * written here, by the code that tells them, and written with a conditional
 * UPDATE that only matches while it is still null.
 *
 * That makes the send idempotent per promotion. Two things can otherwise run
 * this listener twice for the same reservation:
 *
 * - A redelivered or retried job elsewhere in the chain re-running the action
 *   that promoted this member.
 * - Two processes promoting concurrently and both resolving the same row.
 *
 * In both cases the second attempt's UPDATE matches zero rows — the database
 * arbitrates, not this process — and no notification is built. The hold clock
 * (`expires_at`) is untouched by any of this: it is set at promotion and is
 * what the expiry rule reads.
 *
 * `notified_at` is cleared whenever a reservation stops being ready
 * (ReserveBook writes it null on a new reservation; an expiry and a
 * cancellation end the row), so a member who queues for the same book again
 * later is a new reservation with a null column and is told again, which is
 * correct: that is a different promotion.
 *
 * ## A failed send hands the claim back
 *
 * Claiming before sending makes a duplicate impossible and, on its own, makes
 * a **miss** possible: a send that fails for good would leave the column
 * saying "told" with nobody ever having been told.
 *
 * For this message that is the worse outcome of the two, and not by a little.
 * A duplicate is two emails about one book. A miss is a member who is never
 * told, whose `expires_at` runs down anyway, whose hold then expires
 * uncollected, and who — under the rule in docs/business-rules.md — is **not
 * put back in the queue**. They lose the copy and their place in line, with
 * no warning and nothing in the application that shows it happened.
 *
 * So ReservationReadyNotification releases this claim when the job gives up
 * (App\Notifications\Concerns\ReleasesItsClaim): `notified_at` goes back to
 * null and the member can be told late instead of never. The conditional
 * UPDATE below still does its real job, which is arbitrating between workers
 * racing the same promotion.
 *
 * ## What this still does not protect against
 *
 * **A process killed outright.** The release is itself code in the worker, so
 * a SIGKILL, an OOM kill or an evicted container between the claim and the
 * job being committed to the queue runs neither the send nor the release. The
 * window is small but real, and nothing here closes it; what would is a
 * reconciliation pass over claimed rows with no matching notification. It is
 * recorded in docs/business-rules.md, "Known gaps".
 */
class NotifyMemberOfReadyHold
{
    public function handle(ReservationReady $event): void
    {
        // The claim. Only the first caller to find notified_at null gets to
        // send; everybody else matches zero rows and returns.
        $claimed = DB::table('reservations')
            ->where('id', $event->reservation->getKey())
            ->whereNull('notified_at')
            ->update(['notified_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        // Re-read through the relation rather than trusting any model the
        // action happened to hold: a promotion claims a row with an UPDATE,
        // so the member this reservation belongs to is whoever won that
        // claim, and the row has just been written to besides.
        $reservation = Reservation::query()
            ->with(['user', 'book', 'copy'])
            ->whereKey($event->reservation->getKey())
            ->first();

        $reservation?->user?->notify(
            new ReservationReadyNotification($reservation)
        );
    }
}
