<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The loan is open but its copy is recorded as being on the shelf or at the
 * desk. Both cannot be true, so the data is corrupt and the return must not
 * paper over it by overwriting the copy's status.
 */
class CopyRecordInconsistent extends ReturnRefused
{
    public static function forStaff(User $staff): self
    {
        return new self(self::translateFor($staff, 'This loan is still open but its copy is recorded as available or on hold. The records disagree, so the return was not made.'));
    }
}
