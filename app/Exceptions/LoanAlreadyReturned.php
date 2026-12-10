<?php

namespace App\Exceptions;

use App\Models\User;

class LoanAlreadyReturned extends ReturnRefused
{
    public static function forStaff(User $staff): self
    {
        return new self(self::translateFor($staff, 'This loan has already been returned.'));
    }
}
