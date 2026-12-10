<?php

namespace App\Actions;

use App\Enums\CopyStatus;
use App\Events\BookReturned;
use App\Exceptions\CopyCannotBeReturned;
use App\Exceptions\CopyRecordInconsistent;
use App\Exceptions\LoanAlreadyReturned;
use App\Exceptions\ReturnRefused;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Takes one borrowed copy back.
 *
 * The counterpart of BorrowBook, and the one place the returning rules live.
 * A single return does three things that must agree with each other: it frees
 * the copy, it may charge a late fine, and it may hand the copy to the next
 * member in the reservation queue. They all happen in one transaction.
 */
class ReturnBook
{
    public function __construct(
        private CalculateLateFine $lateFine,
        private PromoteNextReservation $promoteNextReservation,
    ) {}

    /**
     * Record the return, or refuse with a ReturnRefused exception.
     *
     * The copy is locked first and the loan is re-read after that, so every
     * check below runs against the database as it is right now rather than
     * against the models the caller happened to hold. Two desks returning the
     * same loan at the same moment therefore take turns, and the second finds
     * the loan already returned.
     *
     * Use the loan this method returns: the one passed in is not updated.
     *
     * @throws ReturnRefused
     */
    public function handle(Loan $loan, User $staff): Loan
    {
        return DB::transaction(function () use ($loan, $staff): Loan {
            $copy = BookCopy::query()->whereKey($loan->book_copy_id)->lockForUpdate()->firstOrFail();
            $lockedLoan = Loan::query()->whereKey($loan->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedLoan->returned_at !== null) {
                throw LoanAlreadyReturned::forStaff($staff);
            }

            if (in_array($copy->status, [CopyStatus::Lost, CopyStatus::Damaged], true)) {
                throw CopyCannotBeReturned::forStaff($staff);
            }

            if (in_array($copy->status, [CopyStatus::Available, CopyStatus::OnHold], true)) {
                throw CopyRecordInconsistent::forStaff($staff);
            }

            $returnedAt = now();

            $lockedLoan->update(['returned_at' => $returnedAt]);

            $this->chargeLateFine($lockedLoan, $copy, $returnedAt);

            // Hands the copy to the next member in line, or puts it back on
            // the shelf, and sets its status either way. CancelReservation
            // frees a copy through the same action, so a returned copy and a
            // cancelled hold are treated identically.
            $this->promoteNextReservation->handle($copy, $returnedAt);

            // Fired after the promotion, so a listener that reads the copy
            // sees where it ended up. Held until the transaction commits
            // (ShouldDispatchAfterCommit), as every domain event here is: a
            // return that rolls back leaves the loan open, and nothing should
            // have announced otherwise.
            //
            // The member promoted by the line above is told by
            // ReservationReady, which PromoteNextReservation fires. This event
            // is about the return itself.
            BookReturned::dispatch($lockedLoan);

            return $lockedLoan;
        });
    }

    /**
     * Charge the fine for a copy that came back after its due date.
     *
     * What the fine is (calendar days late, on the library's calendar, capped
     * at the replacement cost) is decided by CalculateLateFine. This only
     * records it, and records nothing when the copy is not late.
     */
    private function chargeLateFine(Loan $loan, BookCopy $copy, CarbonInterface $returnedAt): void
    {
        $amount = $this->lateFine->handle($loan->due_at, $returnedAt, $copy->book);

        if ($amount > 0) {
            Fine::create(['loan_id' => $loan->getKey(), 'amount' => $amount]);
        }
    }
}
