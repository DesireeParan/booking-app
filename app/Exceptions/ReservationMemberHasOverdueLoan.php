<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The member has an overdue loan. The same rule BorrowBook applies: nothing
 * new is handed out, or queued for, while a book is late back.
 */
class ReservationMemberHasOverdueLoan extends ReservationRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'You have an overdue book. Please return it before reserving another.'));
    }
}
