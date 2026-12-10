<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The member already has a copy of this book out. There is nothing to queue
 * for: they have the book.
 */
class AlreadyHasThisBookOnLoan extends ReservationRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'You already have this book on loan.'));
    }
}
