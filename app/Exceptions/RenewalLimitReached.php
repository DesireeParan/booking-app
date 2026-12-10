<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The loan has already been renewed as many times as the library allows.
 */
class RenewalLimitReached extends RenewalRefused
{
    public static function forActor(User $actor, int $limit): self
    {
        return new self(self::translateFor($actor, 'This loan has reached the maximum number of renewals (:limit).', ['limit' => $limit]));
    }
}
