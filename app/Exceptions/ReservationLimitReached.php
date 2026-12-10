<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The member already holds as many live reservations as the library allows.
 */
class ReservationLimitReached extends ReservationRefused
{
    public static function forActor(User $actor, int $limit): self
    {
        return new self(self::translateFor($actor, 'You already have :limit reservations. Please cancel one before reserving another book.', ['limit' => $limit]));
    }
}
