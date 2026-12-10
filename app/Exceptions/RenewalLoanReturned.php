<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The copy is already back, so there is nothing left to extend.
 */
class RenewalLoanReturned extends RenewalRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'This loan has already been returned, so it cannot be renewed.'));
    }
}
