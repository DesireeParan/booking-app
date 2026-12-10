<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The loan is past its due date, counted in calendar days on the library's
 * own clock exactly as a late fine is. An overdue loan is returned, not renewed.
 */
class RenewalLoanOverdue extends RenewalRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'This loan is overdue, so it cannot be renewed. Please return the book.'));
    }
}
