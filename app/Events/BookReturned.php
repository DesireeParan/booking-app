<?php

namespace App\Events;

use App\Models\Loan;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A borrowed copy came back over the desk.
 *
 * Fired by App\Actions\ReturnBook once the loan is closed, the late fine (if
 * any) is recorded and the copy has been passed on. Nothing listens to it
 * today; it exists so that the return, like the borrow, is something the rest
 * of the application can react to without reaching into the action.
 *
 * The member being told their *own* return happened is not what this is for:
 * they handed the book over in person. ReservationReady, fired from the same
 * transaction, is what reaches the next member in the queue.
 *
 * Deferred until the transaction commits, for the reason given on BookBorrowed.
 */
class BookReturned implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Loan $loan) {}
}
