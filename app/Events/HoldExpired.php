<?php

namespace App\Events;

use App\Models\Reservation;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A member's uncollected hold lapsed and the copy went back to the queue.
 *
 * Fired by App\Actions\ExpireHold for the member who lost the hold. The member
 * who *gains* the copy is told by ReservationReady, fired from the same
 * transaction by PromoteNextReservation, so one expiry can produce two
 * notifications to two different people: that is correct and intended.
 *
 * Deferred until the transaction commits, for the reason given on BookBorrowed.
 */
class HoldExpired implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Reservation $reservation) {}
}
