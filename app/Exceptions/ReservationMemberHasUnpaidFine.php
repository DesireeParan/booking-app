<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The member has an unpaid fine. The same rule BorrowBook applies.
 */
class ReservationMemberHasUnpaidFine extends ReservationRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'You have an unpaid fine. Please pay it before reserving a book.'));
    }
}
