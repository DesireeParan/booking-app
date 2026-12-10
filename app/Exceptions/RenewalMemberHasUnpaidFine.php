<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The member owes a fine. The message does not say "you" because a librarian
 * may be the one reading it.
 */
class RenewalMemberHasUnpaidFine extends RenewalRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'This loan cannot be renewed while there is an unpaid fine on the account.'));
    }
}
