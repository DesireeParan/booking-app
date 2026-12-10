<?php

namespace App\Exceptions;

use App\Models\Reservation;
use RuntimeException;

/**
 * ExpireHold was asked to expire a reservation that must not be expired.
 *
 * Unlike every other refusal in this application, this one is never read by a
 * member or a librarian: nobody asks for a hold to expire, the scheduler just
 * notices that one has. So it does not extend ReservationRefused and carries
 * no translated message. It exists so that a caller which gets its facts
 * wrong (a stale model, a reservation already expired by an earlier run)
 * fails loudly instead of quietly releasing a copy somebody is still holding.
 *
 * The command catches it and skips that reservation; see
 * App\Console\Commands\ExpireHolds.
 */
class HoldNotExpirable extends RuntimeException
{
    /**
     * The reservation is not `ready`, so there is no hold on a copy to lapse.
     *
     * It may be `waiting` (nothing is being kept for them), or already
     * finished: `fulfilled`, `expired` or `cancelled`. In every one of those
     * cases the copy has already gone wherever it was going, and releasing it
     * again would hand one copy to two members.
     */
    public static function notReady(Reservation $reservation): self
    {
        return new self(sprintf(
            'Reservation %d is %s, not ready, so there is no hold to expire.',
            $reservation->getKey(),
            $reservation->status->value,
        ));
    }

    /**
     * The hold has not run out yet on the library clock.
     *
     * The member still has the rest of the day to collect the copy; see
     * ExpireHold::hasLapsed().
     */
    public static function stillWithinHoldPeriod(Reservation $reservation): self
    {
        return new self(sprintf(
            'Reservation %d is held until the end of %s, which has not passed yet.',
            $reservation->getKey(),
            $reservation->expires_at?->toDateString() ?? 'never',
        ));
    }
}
