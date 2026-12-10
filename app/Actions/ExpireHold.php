<?php

namespace App\Actions;

use App\Enums\ReservationStatus;
use App\Events\HoldExpired;
use App\Exceptions\HoldNotExpirable;
use App\Models\BookCopy;
use App\Models\Reservation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lets an uncollected hold lapse and gives the copy back to the queue.
 *
 * A reservation that becomes `ready` has a copy set aside at the desk for it.
 * Until this action existed nothing ever took that copy back: the member who
 * never came in kept it, and everybody queued behind them waited on a copy
 * sitting on a shelf behind the counter. This is the action that ends that.
 *
 * It is deliberately the mirror of CancelReservation. A member who cancels and
 * a member who simply never turns up give back the same copy, and it must go
 * to the same place, so both release it through PromoteNextReservation rather
 * than deciding for themselves. The only difference is the status the
 * reservation is left in, `cancelled` against `expired`, which records which
 * of the two happened.
 */
class ExpireHold
{
    public function __construct(private PromoteNextReservation $promoteNextReservation) {}

    /**
     * Expire the hold, or refuse with HoldNotExpirable.
     *
     * It **refuses** rather than quietly doing nothing, because every caller
     * here is a program rather than a person. A no-op would let a second run
     * over the same reservation, or a caller holding a model loaded minutes
     * ago, look exactly like a successful expiry, and the one thing this
     * action must never do is release a copy twice. The command that drives it
     * catches the refusal and counts the reservation as skipped, which is what
     * makes running it twice safe; see App\Console\Commands\ExpireHolds.
     *
     * The copy is locked first and the reservation is re-read under that lock,
     * in the same order and for the same reason as CancelReservation: every
     * action that moves a copy between members takes the copy's lock, so
     * taking it here orders this expiry against a collection at the desk, a
     * cancellation or a return of the same copy. A member collecting their
     * hold at the very moment the scheduler runs therefore either gets the
     * book (BorrowBook commits first, the reservation is `fulfilled`, and this
     * refuses) or does not (this commits first and the copy has moved on), and
     * never both.
     *
     * Returns the reservation the copy was handed on to, or null when nobody
     * was waiting and it went back on the shelf. The caller gets this from the
     * transaction that did the work rather than having to go and look
     * afterwards, which is what lets the command count promotions honestly.
     *
     * @return Reservation|null The member promoted, or null when the copy was shelved.
     *
     * @throws HoldNotExpirable
     */
    public function handle(Reservation $reservation): ?Reservation
    {
        return DB::transaction(function () use ($reservation): ?Reservation {
            $copy = $this->lockHeldCopy($reservation);

            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== ReservationStatus::Ready) {
                throw HoldNotExpirable::notReady($locked);
            }

            if (! $this->hasLapsed($locked, now())) {
                throw HoldNotExpirable::stillWithinHoldPeriod($locked);
            }

            $heldCopyId = $locked->copy_id;

            $locked->update([
                'status' => ReservationStatus::Expired,
                'copy_id' => null,
                'expires_at' => null,
            ]);

            // The member who lost the hold is told here. It is fired before
            // the promotion below rather than after, so that a reader of the
            // two events sees them in the order they happened: this member's
            // hold ended, then the copy went to somebody else. Both are held
            // until the transaction commits either way
            // (ShouldDispatchAfterCommit), so the ordering is about meaning,
            // not timing — nothing is sent until the expiry is permanent.
            //
            // It carries the reservation in its expired state, which is why
            // HoldExpiredNotification links to the book rather than the copy:
            // `copy_id` has just been cleared.
            HoldExpired::dispatch($locked);

            // A `ready` reservation always names a copy, so this is normally
            // not null. If a bad row ever reaches here there is simply no copy
            // to hand on, and the reservation is still correctly expired.
            if ($heldCopyId === null) {
                return null;
            }

            $heldCopy = $copy !== null && $copy->getKey() === $heldCopyId
                ? $copy
                : BookCopy::query()->whereKey($heldCopyId)->lockForUpdate()->firstOrFail();

            // The same code a return and a cancellation use: the next member
            // in line is promoted and the copy stays `on_hold` under their
            // name, or nobody is waiting and it goes back on the shelf.
            return $this->promoteNextReservation->handle($heldCopy, now());
        });
    }

    /**
     * Every `ready` reservation whose hold has run out by $at.
     *
     * The cutoff is the start of the current library day expressed in UTC: a
     * hold expires once its whole expiry day is behind us, which is exactly
     * what hasLapsed() decides for one row. Keeping the two in one class means
     * the command cannot select a row this action would then refuse.
     *
     * Ordered by id so a long run works through the queue oldest-first, which
     * is the order everything else in this application treats reservations in.
     *
     * @return Builder<Reservation>
     */
    public function lapsedBy(CarbonInterface $at): Builder
    {
        return Reservation::query()
            ->where('status', ReservationStatus::Ready)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $this->startOfLibraryDay($at))
            ->orderBy('id');
    }

    /**
     * Whether this hold's last day is over on the library's own calendar.
     *
     * **A hold is a whole-day thing, not an exact timestamp.** `expires_at` is
     * a timestamp because PromoteNextReservation writes "now plus three days",
     * and "now" is a moment; but the member was promised three *days*, and
     * every other rule this application states to a member counts calendar
     * days on the library clock (config('library.timezone')) rather than
     * 24-hour blocks: a fine, an overdue loan, a due date. If this read the
     * timestamp exactly, a hold granted at 14:30 on Monday would lapse at
     * 14:30 on Thursday, and a member who came in at 16:00 on the third day
     * would be told their three-day hold had run out partway through its third
     * day. That is the kind of inconsistency a librarian cannot defend at the
     * desk.
     *
     * So the timestamp is read as naming a *day*, and the hold lives until the
     * end of it. A hold whose `expires_at` falls anywhere on Thursday is good
     * all Thursday on the library clock and lapses when Friday begins there.
     * The member always gets at least the number of days configured, and never
     * loses the copy part-way through one.
     */
    private function hasLapsed(Reservation $reservation, CarbonInterface $at): bool
    {
        if ($reservation->expires_at === null) {
            return false;
        }

        return $reservation->expires_at->lessThan($this->startOfLibraryDay($at));
    }

    /**
     * Midnight at the start of the library day $at falls on, as a UTC moment.
     *
     * Timestamps are stored in UTC, so the comparison must happen in UTC; the
     * *day* boundary, though, is the library's. The moment is moved to the
     * library timezone to find out which day it is there, midnight of that day
     * in that timezone is taken, and the result is handed back in UTC. With
     * Asia/Manila that is 16:00 UTC the previous day, so a hold stored as
     * 06:00 UTC Thursday (14:00 Manila) still counts as live all through the
     * Manila Thursday and only lapses at 16:00 UTC Thursday.
     *
     * CalculateLateFine does the same job for fines. It is not shared with
     * this because it answers a different question (how many whole days lie
     * between two moments), and returning a comparable instant for one moment
     * is a smaller thing than extracting a collaborator for.
     */
    private function startOfLibraryDay(CarbonInterface $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at)
            ->setTimezone(config('library.timezone'))
            ->startOfDay()
            ->utc();
    }

    /**
     * Lock the copy this reservation appears to be holding, before the
     * reservation itself is re-read.
     *
     * The copy id comes from the caller's model, which may be stale, so this
     * is only a best guess at which row will matter; handle() locks the real
     * one if the re-read disagrees. Taking it first is what orders this
     * transaction against a borrow, a return or a cancellation of that copy.
     * Exactly the reasoning in CancelReservation::lockHeldCopy().
     */
    private function lockHeldCopy(Reservation $reservation): ?BookCopy
    {
        if ($reservation->copy_id === null) {
            return null;
        }

        return BookCopy::query()->whereKey($reservation->copy_id)->lockForUpdate()->first();
    }
}
