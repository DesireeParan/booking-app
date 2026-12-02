<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * A copy of this book is on the shelf right now, so there is no queue to
 * join: the member should borrow it instead of reserving it.
 */
class CopyAvailableToBorrow extends ReservationRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'A copy of this book is available now, so you can borrow it instead of reserving it.'));
    }
}
