<?php

namespace App\Actions;

use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Events\BookBorrowed;
use App\Exceptions\BorrowingRefused;
use App\Exceptions\BorrowLimitReached;
use App\Exceptions\CopyNotAvailable;
use App\Exceptions\CopyOnHoldForAnother;
use App\Exceptions\MemberHasOverdueLoan;
use App\Exceptions\MemberHasUnpaidFine;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lends one physical copy to one member.
 *
 * This is the only place the borrowing rules live. The desk controller and the
 * GraphQL mutation both call handle() and add nothing of their own, so a rule
 * changed here changes everywhere at once.
 */
class BorrowBook
{
    /**
     * Lend the copy to the member, or refuse with a BorrowingRefused exception.
     *
     * Everything happens inside one transaction. The copy (and then the
     * member) is re-read with a row lock first, so the checks below run
     * against the database as it is right now rather than against the models
     * the caller happened to hold. The locks are always taken in the same
     * order, copy then member, so two transactions can never wait on each
     * other in a circle.
     *
     * @throws BorrowingRefused
     */
    public function handle(User $member, BookCopy $copy): Loan
    {
        return DB::transaction(function () use ($member, $copy): Loan {
            $lockedCopy = BookCopy::query()->whereKey($copy->getKey())->lockForUpdate()->firstOrFail();

            $this->lockMember($member);

            if (! $this->canBeLent($lockedCopy)) {
                throw CopyNotAvailable::forMember($member);
            }

            $limit = (int) config('library.max_active_loans');

            if ($member->loans()->whereNull('returned_at')->count() >= $limit) {
                throw BorrowLimitReached::forMember($member, $limit);
            }

            if ($member->loans()->overdue()->exists()) {
                throw MemberHasOverdueLoan::forMember($member);
            }

            if ($member->fines()->whereNull('fines.paid_at')->exists()) {
                throw MemberHasUnpaidFine::forMember($member);
            }

            if ($this->isHeldForSomeoneElse($lockedCopy, $member)) {
                throw CopyOnHoldForAnother::forMember($member);
            }

            $loan = Loan::create([
                'user_id' => $member->getKey(),
                'book_copy_id' => $lockedCopy->getKey(),
                'borrowed_at' => now(),
                'due_at' => now()->addDays((int) config('library.loan_period_days')),
                'renewals' => 0,
            ]);

            $lockedCopy->update(['status' => CopyStatus::OnLoan]);

            Reservation::query()
                ->where('user_id', $member->getKey())
                ->where('book_id', $lockedCopy->book_id)
                ->where(function (Builder $query) use ($lockedCopy): void {
                    $query->where('status', ReservationStatus::Waiting)
                        ->orWhere(function (Builder $query) use ($lockedCopy): void {
                            $query->where('status', ReservationStatus::Ready)
                                ->where('copy_id', $lockedCopy->getKey());
                        });
                })
                ->update(['status' => ReservationStatus::Fulfilled]);

            // Dispatched inside the transaction but delivered after it:
            // BookBorrowed implements ShouldDispatchAfterCommit, so the
            // dispatcher holds it on the transaction manager and only runs the
            // listeners once this commits. A borrow that rolls back — a
            // deadlock, a later failure, the request dying — therefore never
            // sends a receipt for a loan nobody has.
            BookBorrowed::dispatch($loan);

            return $loan;
        });
    }

    /**
     * Lock the member's row until the transaction ends.
     *
     * The copy lock stops two people taking the same copy. It does not stop
     * one member being handed two different copies at the same instant, both
     * passing the "fewer than the limit" check. Locking the member closes that
     * gap.
     */
    private function lockMember(User $member): void
    {
        User::query()->whereKey($member->getKey())->lockForUpdate()->value('id');
    }

    /**
     * Whether the copy is in a state that can be handed over at the desk.
     *
     * A copy on the shelf can. So can a copy kept at the desk, because that is
     * exactly the copy a member comes to collect, but only when a ready
     * reservation names it. An on-hold copy nobody is waiting for is not
     * lendable. Whose reservation it is gets checked by isHeldForSomeoneElse().
     */
    private function canBeLent(BookCopy $copy): bool
    {
        return match ($copy->status) {
            CopyStatus::Available => true,
            CopyStatus::OnHold => $this->readyHoldsOn($copy)->exists(),
            default => false,
        };
    }

    /**
     * Whether this very copy is being kept at the desk for another member.
     *
     * A hold belongs to one copy, through the reservation's copy_id. Holds on
     * other copies of the same book, or for other books, say nothing about
     * this one, so two members can each have a different copy of a title
     * waiting and each collect theirs.
     */
    private function isHeldForSomeoneElse(BookCopy $copy, User $member): bool
    {
        return $this->readyHoldsOn($copy)
            ->where('user_id', '!=', $member->getKey())
            ->exists();
    }

    /**
     * The ready reservations that name this copy as the one kept for them.
     *
     * @return Builder<Reservation>
     */
    private function readyHoldsOn(BookCopy $copy): Builder
    {
        return Reservation::query()
            ->where('copy_id', $copy->getKey())
            ->where('status', ReservationStatus::Ready);
    }
}
