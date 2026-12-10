<?php

namespace App\Events;

use App\Models\Reservation;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A copy is being kept at the desk for the member who had waited longest.
 *
 * Fired by App\Actions\PromoteNextReservation, and only there. A copy comes
 * free in three different ways — a return, a cancellation and an expiry — and
 * all three release it through that one action, so firing from it means every
 * promotion notifies the member, whichever of the three caused it. Firing from
 * ReturnBook instead would have reached two members out of three and nobody
 * would have noticed which one was missing.
 *
 * This is the event that closes the gap recorded in docs/business-rules.md:
 * `notified_at` was being written while nothing was ever sent, so the hold
 * clock started against a member who had not been told they had a hold.
 *
 * Deferred until the transaction commits, for the reason given on BookBorrowed:
 * a promotion that rolls back must not have emailed anybody.
 */
class ReservationReady implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Reservation $reservation) {}
}
