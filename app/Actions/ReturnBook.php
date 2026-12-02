<?php

namespace App\Actions;

use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\CopyCannotBeReturned;
use App\Exceptions\CopyRecordInconsistent;
use App\Exceptions\LoanAlreadyReturned;
use App\Exceptions\ReturnRefused;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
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
    public function __construct(private CalculateLateFine $lateFine) {}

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

            $promoted = $this->promoteNextWaitingReservation($copy, $returnedAt);

            $copy->update(['status' => $promoted ? CopyStatus::OnHold : CopyStatus::Available]);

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

    /**
     * Keep the copy for the member who has waited longest for this book.
     *
     * "Longest" is the lowest reservation id among the book's waiting
     * reservations. The reservation is claimed with an update that only
     * matches while it is still waiting, so when two copies of the same book
     * come back at the same moment they cannot both claim the same member:
     * the one that loses finds nothing changed and moves on to the next
     * member in line.
     *
     * @return bool Whether a reservation was promoted.
     */
    private function promoteNextWaitingReservation(BookCopy $copy, CarbonInterface $returnedAt): bool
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
                return false;
            }

            $claimed = Reservation::query()
                ->whereKey($next->getKey())
                ->where('status', ReservationStatus::Waiting)
                ->update([
                    'status' => ReservationStatus::Ready,
                    'copy_id' => $copy->getKey(),
                    'notified_at' => $returnedAt,
                    'expires_at' => $returnedAt->copy()->addDays((int) config('library.hold_days')),
                ]);

            if ($claimed > 0) {
                return true;
            }

            // Somebody else got there first. Only look further down the queue,
            // so the loop always moves forward and cannot spin on one row.
            $alreadyTried = $next->getKey();
        }
    }
}
