<?php

namespace App\Actions;

use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\AlreadyHasThisBookOnLoan;
use App\Exceptions\AlreadyReservedThisBook;
use App\Exceptions\CopyAvailableToBorrow;
use App\Exceptions\ReservationLimitReached;
use App\Exceptions\ReservationMemberHasOverdueLoan;
use App\Exceptions\ReservationMemberHasUnpaidFine;
use App\Exceptions\ReservationRefused;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Puts a member in the queue for a book.
 *
 * The one place the reserving rules live. The book page and the GraphQL
 * mutation both call handle() and add nothing of their own, so a rule changed
 * here changes everywhere at once.
 *
 * The queue itself is not stored. A member's place in it is derived from the
 * order the waiting reservations were made (Reservation::scopeWithQueuePosition),
 * so nothing has to be renumbered when somebody leaves the queue.
 */
class ReserveBook
{
    /**
     * The statuses that mean a reservation is still live: the member is in
     * the queue, or a copy is being kept for them. Anything else (fulfilled,
     * expired, cancelled) is history and counts for nothing.
     *
     * @var list<ReservationStatus>
     */
    public const LIVE_STATUSES = [
        ReservationStatus::Waiting,
        ReservationStatus::Ready,
    ];

    /**
     * Queue the member for the book, or refuse with a ReservationRefused exception.
     *
     * **The book's copies are locked before anything is checked.** This is the
     * constraint the RenewLoan work identified, and it is what makes a
     * reservation and a renewal mutually exclusive: RenewLoan locks the loan's
     * copy row, so if this action takes the same rows first, a renewal
     * arriving at the same moment waits here and then sees the queue this
     * transaction committed. Without the lock both would succeed and a member
     * would have renewed a book somebody had queued for an instant earlier;
     * tests/Concurrency/RenewLockContentionTest.php shows both outcomes.
     *
     * The lock is taken over every copy of the book, ordered by id, for two
     * reasons. A reservation is for a title, not a copy, so no single row
     * stands for it; and a consistent order means two transactions touching
     * the same book's copies can never hold one row each and wait on each
     * other.
     *
     * The member is locked next, after the copies, which is the same order
     * BorrowBook takes (copy, then member), so the two cannot deadlock.
     *
     * @throws ReservationRefused
     */
    public function handle(User $member, Book $book): Reservation
    {
        return DB::transaction(function () use ($member, $book): Reservation {
            $copies = $this->lockCopiesOf($book);

            $this->lockMember($member);

            if ($this->hasLiveReservationFor($member, $book)) {
                throw AlreadyReservedThisBook::forActor($member);
            }

            if ($this->hasThisBookOnLoan($member, $book)) {
                throw AlreadyHasThisBookOnLoan::forActor($member);
            }

            if ($this->aCopyIsOnTheShelf($copies)) {
                throw CopyAvailableToBorrow::forActor($member);
            }

            if ($member->loans()->overdue()->exists()) {
                throw ReservationMemberHasOverdueLoan::forActor($member);
            }

            if ($member->fines()->whereNull('fines.paid_at')->exists()) {
                throw ReservationMemberHasUnpaidFine::forActor($member);
            }

            $limit = (int) config('library.max_reservations');

            if ($this->liveReservationsOf($member)->count() >= $limit) {
                throw ReservationLimitReached::forActor($member, $limit);
            }

            return Reservation::create([
                'user_id' => $member->getKey(),
                'book_id' => $book->getKey(),
                'copy_id' => null,
                'status' => ReservationStatus::Waiting,
                'notified_at' => null,
                'expires_at' => null,
            ]);
        });
    }

    /**
     * Lock every copy of the book until the transaction ends, and return them.
     *
     * Ordered by id so that two transactions reserving the same book take the
     * rows in the same order and cannot deadlock on each other. The rows come
     * back from the same query that locks them, so the availability check
     * reads the copies as they are under the lock rather than as some earlier
     * query saw them.
     *
     * @return Collection<int, BookCopy>
     */
    private function lockCopiesOf(Book $book): Collection
    {
        return BookCopy::query()
            ->where('book_id', $book->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Lock the member's row until the transaction ends.
     *
     * The copy locks stop a reservation racing a renewal. They do not stop one
     * member placing two reservations for two different books at the same
     * instant, both passing the "fewer than the limit" check, because those
     * two transactions lock different books' copies and never meet. Locking
     * the member closes that gap, exactly as BorrowBook does for its limit.
     */
    private function lockMember(User $member): void
    {
        User::query()->whereKey($member->getKey())->lockForUpdate()->value('id');
    }

    /**
     * Whether the member is already queueing for, or already holding, this book.
     */
    private function hasLiveReservationFor(User $member, Book $book): bool
    {
        return $this->liveReservationsOf($member)->where('book_id', $book->getKey())->exists();
    }

    /**
     * Every reservation of this member's that still counts against them.
     *
     * @return Builder<Reservation>
     */
    private function liveReservationsOf(User $member): Builder
    {
        return Reservation::query()
            ->where('user_id', $member->getKey())
            ->whereIn('status', self::LIVE_STATUSES);
    }

    /**
     * Whether the member currently has a copy of this book out.
     *
     * Any copy of the title counts: the member has the book, so there is
     * nothing to queue for. A loan that has been returned does not count.
     */
    private function hasThisBookOnLoan(User $member, Book $book): bool
    {
        return Loan::query()
            ->where('user_id', $member->getKey())
            ->whereNull('returned_at')
            ->whereIn('book_copy_id', BookCopy::query()->where('book_id', $book->getKey())->select('id'))
            ->exists();
    }

    /**
     * Whether any copy of the book is on the shelf right now.
     *
     * Read from the locked rows, so it cannot disagree with what the lock
     * protects. Only `available` counts: a copy on loan, on hold for someone,
     * lost or damaged is not one a member could walk out with.
     *
     * @param  Collection<int, BookCopy>  $copies
     */
    private function aCopyIsOnTheShelf(Collection $copies): bool
    {
        return $copies->contains(fn (BookCopy $copy): bool => $copy->status === CopyStatus::Available);
    }
}
