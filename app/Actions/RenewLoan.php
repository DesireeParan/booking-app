<?php

namespace App\Actions;

use App\Enums\ReservationStatus;
use App\Exceptions\RenewalBookIsWanted;
use App\Exceptions\RenewalLimitReached;
use App\Exceptions\RenewalLoanOverdue;
use App\Exceptions\RenewalLoanReturned;
use App\Exceptions\RenewalMemberHasUnpaidFine;
use App\Exceptions\RenewalRefused;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Gives a member more time with a borrowed copy.
 *
 * The only place the renewing rules live. The member's own page, the desk and
 * the GraphQL mutation all call handle(), and the loans page asks
 * refusalFor() whether to show its renew button, so the button and the rule
 * are the same code and cannot disagree.
 *
 * Staff are not exempt from any rule. They may renew for a member (see
 * LoanPolicy::renewForMember), but they get the same answers the member would.
 */
class RenewLoan
{
    /**
     * Extend the loan, or refuse with a RenewalRefused exception.
     *
     * The copy is locked first and the loan is re-read after that, so every
     * rule runs against the database as it is right now rather than against
     * the model the caller happened to hold. The copy is the lock that matters:
     * whatever else changes what a renewal depends on (a return, another
     * renewal, a reservation joining the queue) has to take the same copy lock
     * to be ordered against this one. Locking only the loan row would not do,
     * because a reservation does not touch it.
     *
     * Use the loan this method returns: the one passed in is not updated.
     *
     * @throws RenewalRefused
     */
    public function handle(Loan $loan, User $actor): Loan
    {
        return DB::transaction(function () use ($loan, $actor): Loan {
            $copy = BookCopy::query()->whereKey($loan->book_copy_id)->lockForUpdate()->firstOrFail();
            $lockedLoan = Loan::query()->whereKey($loan->getKey())->lockForUpdate()->firstOrFail();
            $lockedLoan->setRelation('bookCopy', $copy);

            $refusal = $this->refusalFor($lockedLoan, $actor);

            if ($refusal !== null) {
                throw $refusal;
            }

            $lockedLoan->update([
                'due_at' => $lockedLoan->due_at->copy()->addDays((int) config('library.renewal_days')),
                'renewals' => $lockedLoan->renewals + 1,
            ]);

            return $lockedLoan;
        });
    }

    /**
     * The reason this loan cannot be renewed right now, or null when it can.
     *
     * This is the rule itself, written once. handle() calls it under the row
     * locks and throws what it returns. The loans page calls it with no locks
     * to decide whether to offer the button, which makes the answer advisory:
     * it can be true when the member clicks and false a moment later, and
     * handle() then refuses. It never writes anything.
     *
     * The rules are checked in this order and the first that fails wins. The
     * cheap ones that need no query come first.
     *
     * The message is translated for $actor, the person who will read it.
     */
    public function refusalFor(Loan $loan, User $actor): ?RenewalRefused
    {
        if ($this->isReturned($loan)) {
            return RenewalLoanReturned::forActor($actor);
        }

        $limit = (int) config('library.max_renewals');

        if ($this->hasUsedAllRenewals($loan, $limit)) {
            return RenewalLimitReached::forActor($actor, $limit);
        }

        if ($loan->isOverdue()) {
            return RenewalLoanOverdue::forActor($actor);
        }

        if ($this->isWantedByAnotherMember($loan)) {
            return RenewalBookIsWanted::forActor($actor);
        }

        if ($this->borrowerOwesAFine($loan)) {
            return RenewalMemberHasUnpaidFine::forActor($actor);
        }

        return null;
    }

    protected function isReturned(Loan $loan): bool
    {
        return $loan->returned_at !== null;
    }

    protected function hasUsedAllRenewals(Loan $loan, int $limit): bool
    {
        return $loan->renewals >= $limit;
    }

    /**
     * Whether renewing would keep the book from another member.
     *
     * Two cases: somebody is queueing for this book (a waiting reservation on
     * the book, whichever copy comes free first), or somebody has been promised
     * this very copy (a ready reservation naming it). A ready reservation that
     * names a different copy of the book does not count: that member already
     * has their copy set aside and renewing this one takes nothing from them.
     * The borrower's own reservations never count; renewing cannot keep a book
     * from the person who has it.
     */
    protected function isWantedByAnotherMember(Loan $loan): bool
    {
        $bookId = $loan->bookCopy->book_id;

        return Reservation::query()
            ->where('user_id', '!=', $loan->user_id)
            ->where(function (Builder $query) use ($bookId, $loan): void {
                $query->where(function (Builder $query) use ($bookId): void {
                    $query->where('book_id', $bookId)
                        ->where('status', ReservationStatus::Waiting);
                })->orWhere(function (Builder $query) use ($loan): void {
                    $query->where('copy_id', $loan->book_copy_id)
                        ->where('status', ReservationStatus::Ready);
                });
            })
            ->exists();
    }

    /**
     * Whether the borrower has any unpaid fine, on any loan. A paid one does not count.
     */
    protected function borrowerOwesAFine(Loan $loan): bool
    {
        return Fine::query()
            ->whereNull('paid_at')
            ->whereIn('loan_id', Loan::query()->where('user_id', $loan->user_id)->select('id'))
            ->exists();
    }
}
