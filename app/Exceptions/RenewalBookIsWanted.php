<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * Another member is queueing for this book, or has been promised this very
 * copy. Renewing would keep the book from them.
 */
class RenewalBookIsWanted extends RenewalRefused
{
    public static function forActor(User $actor): self
    {
        return new self(self::translateFor($actor, 'This book cannot be renewed because someone else is waiting for it.'));
    }
}
