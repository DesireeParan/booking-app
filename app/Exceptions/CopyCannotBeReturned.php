<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The copy is recorded as lost or damaged, which a plain return must not
 * overwrite. A separate action will handle those.
 */
class CopyCannotBeReturned extends ReturnRefused
{
    public static function forStaff(User $staff): self
    {
        return new self(self::translateFor($staff, 'This copy is recorded as lost or damaged, so it cannot be returned here.'));
    }
}
