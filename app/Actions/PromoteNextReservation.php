<?php

namespace App\Actions;

use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Models\BookCopy;
use App\Models\Reservation;
use Carbon\CarbonInterface;

/**
 * Decides what happens to a copy that has just come free.
 *
 * One copy frees up in two different ways: a member returns it (ReturnBook)
 * or a member cancels the ready hold that was keeping it (CancelReservation).
 * Both must do exactly the same thing with it, so both call this. Writing it
 * twice would let the return path and the cancel path drift apart, which is
 * the sort of difference nobody notices until a copy is quietly lost to the
 * shelf while somebody is still queueing for it.
 *
 * The caller is responsible for the transaction and for holding the copy's
 * row lock. This action assumes both and takes neither.
 */
class PromoteNextReservation
{
    /**
     * Hand the copy to the next member in line, or put it back on the shelf.
     *
     * Sets the copy's status as a side effect: `on_hold` when somebody was
     * promoted, `available` when nobody was waiting. The copy model passed in
     * is updated, so the caller can read its new status.
     *
     * @param  CarbonInterface  $at  The moment the copy came free; the hold is
     *                               counted from here.
     * @return Reservation|null The reservation promoted, or null when nobody was waiting.
     */
    public function handle(BookCopy $copy, CarbonInterface $at): ?Reservation
    {
        $promoted = $this->claimNextWaitingReservation($copy, $at);

        $copy->update(['status' => $promoted !== null ? CopyStatus::OnHold : CopyStatus::Available]);

        return $promoted;
    }

    /**
     * Keep the copy for the member who has waited longest for this book.
     *
     * "Longest" is the lowest reservation id among the book's waiting
     * reservations. The reservation is claimed with an update that only
     * matches while it is still waiting, so when two copies of the same book
     * come free at the same moment they cannot both claim the same member:
     * the one that loses finds nothing changed and moves on to the next
     * member in line.
     */
    private function claimNextWaitingReservation(BookCopy $copy, CarbonInterface $at): ?Reservation
    {
        $alreadyTried = 0;

        while (true) {
            $next = Reservation::query()
                ->where('book_id', $copy->book_id)
                ->where('status', ReservationStatus::Waiting)
                ->where('id', '>', $alreadyTried)
                ->orderBy('id')
                ->first();

            if ($next === null) {
                return null;
            }

            $claimed = Reservation::query()
                ->whereKey($next->getKey())
                ->where('status', ReservationStatus::Waiting)
                ->update([
                    'status' => ReservationStatus::Ready,
                    'copy_id' => $copy->getKey(),
                    'notified_at' => $at,
                    'expires_at' => $at->copy()->addDays((int) config('library.hold_days')),
                ]);

            if ($claimed > 0) {
                return $next->refresh();
            }

            // Somebody else got there first. Only look further down the queue,
            // so the loop always moves forward and cannot spin on one row.
            $alreadyTried = $next->getKey();
        }
    }
}
