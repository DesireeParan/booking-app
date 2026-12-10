<?php

namespace App\Events;

use App\Models\Loan;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A copy was handed to a member at the desk.
 *
 * Fired by App\Actions\BorrowBook, which is the only place a loan is created,
 * so anything that must happen on a borrow can listen here rather than being
 * written into the desk controller and the GraphQL mutation separately.
 *
 * **It implements ShouldDispatchAfterCommit.** The action fires it from inside
 * its transaction, and the dispatcher holds it until that transaction commits.
 * A borrow that is rolled back — a later check refusing, a deadlock, the
 * request dying — therefore sends no receipt for a loan that does not exist.
 */
class BookBorrowed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Loan $loan) {}
}
