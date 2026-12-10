<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The member already has a live reservation (waiting or ready) for this book.
 * Queueing twice would give them two places in one queue.
 */
class AlreadyReservedThisBook extends ReservationRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'You already have a reservation for this book.'));
    }
}
