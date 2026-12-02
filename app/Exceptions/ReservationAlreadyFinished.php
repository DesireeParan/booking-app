<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The reservation has already been fulfilled, expired or cancelled, so there
 * is nothing left to cancel.
 */
class ReservationAlreadyFinished extends ReservationRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'This reservation is already finished, so it cannot be cancelled.'));
    }
}
