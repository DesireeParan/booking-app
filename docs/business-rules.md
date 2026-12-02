# Business rules

The rules the library enforces. The code that enforces each one is named so a
change here can be matched to a change there.

## Borrowing a book

Enforced in one place: `App\Actions\BorrowBook`. The librarian desk
(`POST /desk/loans`) and the GraphQL `borrowBook` mutation both call it.

| Number | Value | Where it is set |
| --- | --- | --- |
| Most books a member may have out at once | 3 | `config/library.php` → `max_active_loans` |
| Loan period | 14 days | `config/library.php` → `loan_period_days` |

A copy can be lent only when every one of these holds, checked in this order.
The first one that fails refuses the loan and nothing is written.

1. The copy's status is `available`, or it is `on_hold` and a `ready`
   reservation names it (see "Holds" below). Any other status refuses. The copy
   is re-read from the database with a row lock inside the transaction, so a
   model that was loaded earlier and has gone stale does not count.
2. The member has fewer than 3 active loans (a loan is active while
   `returned_at` is empty).
3. The member has no overdue loan (still out, `due_at` in the past).
4. The member has no unpaid fine (`paid_at` empty). A paid fine does not block.
5. This copy is not being kept at the desk for another member: no `ready`
   reservation names this copy (`reservations.copy_id`) for anyone but the
   member borrowing.

When the loan goes ahead:

- A loan is created with `borrowed_at` now, `due_at` 14 days from now and
  `renewals` 0.
- The copy's status becomes `on_loan`.
- The member's `waiting` reservations for that book, and their `ready`
  reservation for this copy, become `fulfilled`. A `ready` reservation of theirs
  for a different copy is left alone, because that copy is still being kept.

All of this happens in one database transaction. If any write fails, none of it
is kept.

### Holds

A reservation becomes `ready` when a copy is set aside for it. That copy is
recorded in `reservations.copy_id` (nullable: a `waiting` reservation has no
copy yet) and the copy's status is `on_hold`. A hold belongs to that one copy:

- Only the member holding the reservation can borrow the held copy.
- Holds on other copies of the same book, or on other books, do not affect
  it, so several members can each have their own copy of a title waiting.
- A reservation that is no longer `ready` (fulfilled, expired or cancelled) holds
  nothing.

### Who may lend

Only a librarian or an administrator ("staff", see `User::isStaff()`), enforced
by the `role:librarian,admin` route middleware and by `LoanPolicy::checkOut`.

### Refusal messages

Each refusal is its own exception under `App\Exceptions`, all extending
`BorrowingRefused`. The message is translated into the **member's** saved
language, not the language of the librarian making the request. The strings are
in `lang/en.json` and `lang/fil.json`.

| Rule | Exception | Form field |
| --- | --- | --- |
| Copy not available | `CopyNotAvailable` | `barcode` |
| Copy held for another member | `CopyOnHoldForAnother` | `barcode` |
| 3 active loans | `BorrowLimitReached` | `member_id` |
| Overdue loan | `MemberHasOverdueLoan` | `member_id` |
| Unpaid fine | `MemberHasUnpaidFine` | `member_id` |
