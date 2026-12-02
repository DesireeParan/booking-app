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

## Returning a book

Enforced in one place: `App\Actions\ReturnBook`. The librarian desk
(`POST /desk/loans/{loan}/return`) and the GraphQL `returnBook` mutation both
call it. Only staff may return a loan, enforced by the `role:librarian,admin`
route middleware and by `LoanPolicy::checkIn`.

| Number | Value | Where it is set |
| --- | --- | --- |
| Fine for each calendar day late (library calendar) | 10 | `config/library.php` → `fine_per_day` |
| Fallback fine cap, only for a book with no `replacement_cost` of its own | 500 | `config/library.php` → `default_replacement_cost` |
| How long a promoted copy is kept at the desk | 3 days | `config/library.php` → `hold_days` |
| The library's calendar for counting days late | Asia/Manila | `config/library.php` → `timezone` (not `app.timezone`) |
| Price of replacing one book | per book, optional | `books.replacement_cost` (nullable) |

Inside one transaction, with the copy locked first and the loan re-read after
that, a return does this, in order:

1. Refuses if the loan already has a `returned_at` (`LoanAlreadyReturned`).
   Refuses if the copy is `lost` or `damaged` (`CopyCannotBeReturned`): a
   plain return never overwrites those states.
   Refuses if the copy is `available` or `on_hold` while this loan is still open
   (`CopyRecordInconsistent`): that is corrupt data, so it is reported, not
   silently overwritten. Only a copy that is `on_loan` can be returned. Recording a copy as lost or
   damaged is a separate action, not built yet. Nothing is written on a refusal.
2. Sets `returned_at` to now.
3. Charges a fine if the copy came back after `due_at` (see below).
4. Decides the copy's next state (see "What happens to the copy").

If any write fails, none of them is kept.

### The late fine

- 10 for each **calendar day** late. Dates are compared, not timestamps: a
  book due on Monday and returned at any time on Tuesday is 1 day late, even
  at one second past midnight; returned later on Monday itself it is not late
  and no fine row is created. Due Monday and returned on Saturday is 5 days
  (50), however early that Saturday morning is.
- **Which clock.** Days are counted by the **library's own calendar**,
  `config('library.timezone')`, which is **Asia/Manila**. Both `due_at` and
  `returned_at` are converted to that timezone before their dates are compared.
  This is what a member at the desk experiences: a return at 7am on Tuesday is
  a Tuesday return and, for a book due Monday, 1 day late, even though it is
  still 11pm Monday in UTC.
- **Why there are two timezone settings.** `app.timezone` stays **UTC**:
  timestamps are stored in UTC, which is the right way to record a moment and
  stays correct if the library ever moves or is shown in other zones.
  `library.timezone` is separate because the *rules* members experience (what
  day it is, so whether they are late) belong to the library's clock, not to the
  storage format. Changing `app.timezone` never changes a fine, and changing
  `library.timezone` never changes how anything is stored. A test checks both.
- **Display, not yet done.** Due dates shown in the UI should be rendered in
  `library.timezone`, so what a member reads matches what they are charged. A
  due date of 7am Tuesday in Manila is stored as 11pm Monday UTC, and would be
  shown as Monday if it were rendered in UTC. That belongs to Phase 6 and is not part of this change.
- Capped at the book's replacement cost. The book's own
  `books.replacement_cost` **always wins** when it is set, whether it is higher
  or lower than the default: a book priced at 2000 caps at 2000. Only a book
  whose `replacement_cost` is null falls back to `default_replacement_cost`
  (500). That default is a fallback for unpriced books, **not a global cap**.
  A fine never costs more than the book. A 30-day-late return of a book priced
  at 120 is fined 120, not 300.
- **One implementation.** The whole calculation (calendar days on the library
  clock, rate, cap) lives in `App\Actions\CalculateLateFine`. `ReturnBook` calls
  it to charge a return, and `CirculationSeeder` calls it so the demo fines are
  exactly what the application would charge for the same dates. A test seeds
  the demo data and checks each fine against a real return of the same dates.
  Do not write the rule anywhere else.
- The fine is created unpaid, once, at the moment of return. The database
  enforces this with a unique index on `fines.loan_id`, in addition to the lock.
  Whatever else writes fines must respect it: one fine row per loan. A loan that is
  never returned never gets one; that case belongs to the lost-copy action.

### What happens to the copy

The book's `waiting` reservations decide it.

- **Somebody is waiting.** The oldest waiting reservation is promoted: its
  status becomes `ready`, its `copy_id` is set to the returned copy,
  `notified_at` is now and `expires_at` is 3 days from now. The copy's status
  becomes `on_hold` instead of `available`. It is not offered to anyone else,
  and only that member can borrow it (see "Holds" above).
- **Nobody is waiting.** The copy's status becomes `available` and goes
  straight back on the shelf.

Which reservation is promoted: the one with the **lowest id** among the book's
`waiting` reservations. Ids are handed out in the order reservations were made,
so this is first come, first served. Reservations that are `ready`,
`fulfilled`, `expired` or `cancelled`, and reservations for other books, are
never candidates. Exactly one reservation is promoted per returned copy, so if
three members are waiting, the first gets this copy and the other two keep
waiting for the next one back.

A reservation is claimed with an update that only matches while it is still
`waiting`. If two copies of the same book are returned at the same moment, the
second return finds the first member already claimed and promotes the next
member in line instead of the same one.

### Refusal messages

Each refusal is its own exception under `App\Exceptions`, all extending
`ReturnRefused`. The message is translated into the language of the **staff
member** at the desk, who is the one reading it. On the desk form they appear as
an error on the loan id field.

| Rule | Exception |
| --- | --- |
| Loan already returned | `LoanAlreadyReturned` |
| Copy lost or damaged | `CopyCannotBeReturned` |
| Open loan whose copy is `available` or `on_hold` | `CopyRecordInconsistent` |

## Known gaps

- **No admin UI for a book's replacement cost.** The `/admin/books` routes and
  pages were never built, so there is nowhere in the application to set
  `books.replacement_cost`. Until they exist the per-book fine cap can only be
  set by a seeder or in tinker, and every other book is capped at the
  `default_replacement_cost` fallback (500).
