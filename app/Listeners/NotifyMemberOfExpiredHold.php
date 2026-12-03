<?php

namespace App\Listeners;

use App\Events\HoldExpired;
use App\Notifications\HoldExpiredNotification;

/**
 * Tells the member who did not collect in time that the copy has moved on.
 *
 * Goes to the member who lost the hold, and only to them. The member at the
 * front of the queue is reached by NotifyMemberOfReadyHold, from the
 * ReservationReady that the same expiry fires.
 */
class NotifyMemberOfExpiredHold
{
    public function handle(HoldExpired $event): void
    {
        $event->reservation->user->notify(
            new HoldExpiredNotification($event->reservation)
        );
    }
}
