<?php

namespace App\Actions;

use App\Enums\ReservationStatus;
use App\Exceptions\ReservationAlreadyFinished;
use App\Exceptions\ReservationRefused;
use App\Models\BookCopy;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Takes a member out of the queue for a book.
 *
 * The counterpart of ReserveBook. Cancelling a `waiting` reservation only
 * removes a row from a queue, but cancelling a `ready` one gives back a copy
 * that is being kept at the desk, and that copy must go somewhere: to the next
 * member in line, or back on the shelf. That is the same decision a return
 * makes, so it is the same code (PromoteNextReservation) rather than a second
 * copy of it.
 *
 * Who may cancel is not decided here. ReservationPolicy::cancel settles that
 * at the entry points, as it does for renewals.
 */
class CancelReservation
{
    public function __construct(private PromoteNextReservation $promoteNextReservation) {}

    /**
     * Cancel the reservation, or refuse with a ReservationRefused exception.
     *
     * The copy being held, when there is one, is locked first and the
     * reservation is re-read after that, so the status check runs against the
     * database as it is right now rather than against the model the caller
     * happened to hold. The copy is the lock that matters for the same reason
     * it is in RenewLoan: everything that moves a copy between members takes
     * it, so taking it here orders this cancellation against a return, a
     * renewal or another cancellation of the same copy.
     *
     * A `waiting` reservation holds no copy, so there is nothing to lock and
     * nothing to hand on; only the row's own lock is taken.
     *
     * @throws ReservationRefused
     */
    public function handle(Reservation $reservation, User $actor): void
    {
        DB::transaction(function () use ($reservation, $actor): void {
            $copy = $this->lockHeldCopy($reservation);

            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ReserveBook::LIVE_STATUSES, true)) {
                throw ReservationAlreadyFinished::forActor($actor);
            }

            $wasHolding = $locked->status === ReservationStatus::Ready ? $locked->copy_id : null;

            $locked->update([
                'status' => ReservationStatus::Cancelled,
                'copy_id' => null,
                'expires_at' => null,
            ]);

            // Only a ready reservation was keeping a copy from anyone else.
            // Re-read under the lock rather than trusting the caller's model:
            // the row may have been promoted or expired since it was loaded.
            if ($wasHolding !== null) {
                $heldCopy = $copy !== null && $copy->getKey() === $wasHolding
                    ? $copy
                    : BookCopy::query()->whereKey($wasHolding)->lockForUpdate()->firstOrFail();

                $this->promoteNextReservation->handle($heldCopy, now());
            }
        });
    }

    /**
     * Lock the copy this reservation appears to be holding, before the
     * reservation itself is re-read.
     *
     * The copy id is read from the caller's model, which may be stale, so this
     * is only a best guess at which row will matter. Taking it first is still
     * what orders this transaction against a return or a renewal of that copy.
     * If the re-read shows a different copy, handle() locks that one too; the
     * common case takes one lock and the rare one takes two, in id-independent
     * order only when the row changed underneath us.
     */
    private function lockHeldCopy(Reservation $reservation): ?BookCopy
    {
        if ($reservation->copy_id === null) {
            return null;
        }

        return BookCopy::query()->whereKey($reservation->copy_id)->lockForUpdate()->first();
    }
}
