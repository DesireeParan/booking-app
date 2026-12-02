# Business rules

The rules the library enforces. The code that enforces each one is named so a
change here can be matched to a change there.

## What "overdue" means

One definition, used by every rule below and by everything the member sees.

> A loan is **overdue** when the copy is still out and the library's calendar
> has turned past the day it was due: at least one whole calendar day past
> `due_at` on the library's clock (`config/library.php` → `timezone`,
> Asia/Manila). It is **not** "the due timestamp has passed".

So a loan due at 9am on Monday is not overdue at 3pm on Monday. That is still a
moment it could be returned without a fine, so it is not a moment to show an
overdue badge, refuse a renewal, or turn a member away at the desk. From
Tuesday on the library's calendar it is overdue, everywhere at once.

The day is read on the library's clock, not in UTC. Timestamps are stored in
UTC and `app.timezone` stays UTC, because that is right for storing a moment;
it says nothing about which day a member standing at the desk is living in. At
7am on Tuesday in Manila it is still 11pm Monday in UTC, and the library has
turned the page.

`App\Models\Loan::isOverdue()` is that rule, and `Loan::daysOverdue()` counts
the days by the same measure a late fine uses
(`CalculateLateFine::daysLate()`), so what a member may renew and what they
would be fined for can never disagree. For queries, the `overdue` scope on the
same model says it in SQL; both are pinned to the same instant by
`Loan::firstOverdueMomentUtc()`.

Everything that asks the question calls one of those: the `is_overdue` and
`days_overdue` fields on the loans page (`LoanResource`), `can_renew` and the
renewal refusal (`RenewLoan`), the borrowing refusal (`BorrowBook`), and the
"overdue" filter on `/my/loans`. None of them compares `due_at` to a time
itself. `tests/Feature/OverdueDefinitionTest.php` holds them to it.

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
3. The member has no overdue loan (see
   [What "overdue" means](#what-overdue-means)).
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

## Renewing a loan

Enforced in one place: `App\Actions\RenewLoan`. Three entry points call it and
add no rule of their own:

- the member's own page, `POST /my/loans/{loan}/renew` (`my.loans.renew`);
- the librarian desk, `POST /desk/loans/{loan}/renew` (`desk.loans.renew`);
- the GraphQL `renewLoan(loanId: ID!)` mutation.

| Number | Value | Where it is set |
| --- | --- | --- |
| Times one loan may be renewed | 1 | `config/library.php` → `max_renewals` |
| Days a renewal adds | 7 | `config/library.php` → `renewal_days` |

Inside one transaction, with the loan's **copy locked first** and the loan
re-read after that, a renewal is refused by the first of these that applies.
Nothing is written on a refusal.

1. The loan already has a `returned_at` (`RenewalLoanReturned`).
2. It has already been renewed `max_renewals` times (`RenewalLimitReached`).
3. It is overdue (`RenewalLoanOverdue`), as
   [What "overdue" means](#what-overdue-means) defines it. So a loan due at 9am
   Monday can still be renewed at 3pm Monday, the same moment it could be
   returned without a fine, and is refused from Tuesday on, when returning it
   would cost one day's fine.
4. Someone is waiting for the book (`RenewalBookIsWanted`): another member has a
   `waiting` reservation on the book, or a `ready` reservation that names **this
   copy**. The borrower's own reservations never count. A `ready` reservation
   naming a *different* copy of the book does not count either: that member
   already has a copy set aside and renewing this one takes nothing from them.
5. The borrower has an unpaid fine, on any loan (`RenewalMemberHasUnpaidFine`).
   A paid fine does not block.

When it goes ahead, `due_at` moves by `renewal_days` and `renewals` goes up by one.
Nothing else changes: the copy stays `on_loan`.

### Which date the 7 days are counted from: the current due date

The extension is added to the loan's **current due date**, not to the day the
member asked. A loan due on the 20th and renewed on the 10th is then due on the
27th, not the 17th.

I would defend this to a member as: *renewing never costs you days.* Counted from
today, a member who renews three days early ends up with a due date three days
sooner than the extension they were promised, so renewing early would be punished
and the only sensible thing to do would be to wait until the last day. Counted
from the due date, every member gets exactly one extra `renewal_days` whenever
they ask, and nobody has a reason to leave it late. It also makes the result
predictable: with one renewal of 7 days and a 14-day loan, a loan is never out
more than 21 days from the day it was lent. An overdue loan cannot be renewed, so
the current due date is never in the past and counting from it can never hand out
a due date that has already gone.

### Staff are not exempt from any rule

A librarian or administrator may renew a member's loan **on the member's behalf**
(`LoanPolicy::renewForMember`), and that is all the ability does: it decides who
may ask. Staff bypass **none** of the five rules. The desk gets the same refusals
as the member would, and `RenewLoan::handle()` takes only the loan and the person
asking: there is no override flag to pass.

Why: nothing records who overrode a rule or why, so an unrecorded exception
would be a loophole that cannot be audited. The things staff might want to
override are better fixed at their cause (take payment of the fine, return the
overdue book). If an override is ever needed, it has to arrive with its own policy
ability and a record of who used it and why; adding one is a deliberate change
to this section, not something that happens by passing a different argument.

| Who | Ability | Where |
| --- | --- | --- |
| The member who borrowed the copy, and nobody else | `LoanPolicy::renew` | member page, GraphQL `renewLoan` |
| Staff, for any member | `LoanPolicy::renewForMember` | desk route |

A librarian posting to the member route, or a member posting to the desk route,
gets 403. `renewLoan` in GraphQL is the member's own mutation: a librarian is
refused there too, and a loan that does not exist and a loan that belongs to
someone else produce the same "unauthorized" error, so ids cannot be probed.
There is no GraphQL mutation for staff to renew on a member's behalf; the desk
route is the only way.

### `can_renew` asks the action

`LoanResource` holds no renewal limit and no renewal logic. It calls
`RenewLoan::refusalFor()`, the same method `handle()` runs under its locks, and
shows `can_renew` (true when it returns nothing) and `renewal_refusal` (the
reason, translated for the person looking, or `null`). A test replaces one rule
inside `RenewLoan` and checks the loans page changes with it. The flag is
**advisory**: it is computed without locks, so it can be true when the member
clicks and be refused a moment later. `handle()` is what decides.

Cost: for each loan on the page that gets past the first three rules (the ones
that need no query), the flag costs two small queries (reservations, fines), at
most about 20 extra queries for a page of 10.

### Messages

Each refusal is its own exception under `App\Exceptions`, all extending
`RenewalRefused`. The message is translated into the language of the **person
who asked** (the member on their own page, the librarian at the desk), because
they are the one reading it, and is worded so it reads correctly for either. The
strings are in `lang/en.json` and `lang/fil.json`. A refusal appears as an error
on `loan` on the member's page and on `loan_id` at the desk.

| Rule | Exception |
| --- | --- |
| Loan returned | `RenewalLoanReturned` |
| Renewal limit | `RenewalLimitReached` |
| Overdue | `RenewalLoanOverdue` |
| Someone waiting for the book | `RenewalBookIsWanted` |
| Unpaid fine | `RenewalMemberHasUnpaidFine` |

### How a renewal is ordered against a reservation

A renewal is only ordered against a reservation if both take the **same lock**.
`RenewLoan` locks the loan's copy row (`book_copies`). A reservation does not
touch that row by itself, so without a shared lock it would not wait for a
renewal and a renewal would not see it until it committed: the member could
renew a book somebody queued for a moment earlier, and **both would succeed**.

`App\Actions\ReserveBook` closes that by locking **every copy of the book**
(`select ... for update`, ordered by id) as the first thing it does, before it
checks anything or inserts. The two actions therefore contend on the same rows
and one waits for the other. Whichever order they arrive in, the result is
consistent: if the reservation commits first the renewal waits, sees the queue
and is refused; if the renewal commits first the reservation still goes ahead
(a renewal does not close a queue, it only means the copy comes back later) and
the loan cannot be renewed again past the queue.

`tests/Concurrency/RenewLockContentionTest.php` proves this with **both sides
running as real application code**: `ReserveBook` in the test's own open
transaction and `RenewLoan` in a separate process on its own connection. It
also keeps a control test in which a reservation is written by hand *without*
the copy lock, which does let both succeed; that is the outcome the lock
exists to prevent, and it is why removing the lock from `ReserveBook` would be
a silent correctness regression rather than a performance tweak.

## Reserving a book

Enforced in one place: `App\Actions\ReserveBook`. Two entry points call it and
add no rule of their own:

- the book's page, `POST /books/{book}/reserve` (`books.reserve`);
- the GraphQL `reserveBook(bookId: ID!)` mutation.

A reservation is always placed **for the member making the request**. Neither
entry point takes a member argument, so nobody can queue on somebody else's
behalf, and there is no staff route for it.

| Number | Value | Where it is set |
| --- | --- | --- |
| Most live reservations a member may hold at once | 3 | `config/library.php` → `max_reservations` |
| How long a promoted copy is kept at the desk | 3 days | `config/library.php` → `hold_days` |

**Why 3.** It matches `max_active_loans`. A reservation is a claim on a future
loan, so a member who may only have 3 books out at once gains nothing from
queueing for a fourth: they could not collect it without returning something
first. What they would do is hold a place in a queue they cannot clear, ahead
of members who could borrow the book now. Tying the two numbers together keeps
the queue made of people who can actually take the book. Only **live**
reservations count (`waiting` or `ready`); `fulfilled`, `expired` and
`cancelled` ones are history and count for nothing, so this limits what a
member is holding, never how many books they have ever reserved.

Inside one transaction, with **the book's copies locked before anything is
checked** (see
[How a renewal is ordered against a reservation](#how-a-renewal-is-ordered-against-a-reservation)),
a reservation is refused by the first of these that applies. Nothing is written
on a refusal.

1. The member already has a live reservation for this book
   (`AlreadyReservedThisBook`). One member, one place in a queue.
2. The member already has a copy of this book out on loan
   (`AlreadyHasThisBookOnLoan`). They have the book; there is nothing to queue
   for. A loan they have already returned does not count.
3. A copy is on the shelf right now (`CopyAvailableToBorrow`): they should
   borrow it rather than queue for it. Only `available` counts — a copy that is
   on loan, on hold for somebody, lost or damaged is not one they could walk
   out with. Read from the locked rows, so it cannot disagree with the lock.
4. The member has an overdue loan (`ReservationMemberHasOverdueLoan`), by the
   same [definition](#what-overdue-means) and the same
   `Loan::isOverdue()`/`overdue` scope `BorrowBook` uses.
5. The member has an unpaid fine (`ReservationMemberHasUnpaidFine`). A paid
   fine does not block.
6. The member already holds `max_reservations` live reservations
   (`ReservationLimitReached`).

When it goes ahead a reservation is created `waiting`, with `copy_id`,
`notified_at` and `expires_at` all empty: nothing is being kept for them yet.
It becomes `ready` only when a copy is handed to it (see
[What happens to the copy](#what-happens-to-the-copy)).

### The queue position is derived, never stored

A member's place in the queue is **not a column**. It is counted when it is
read, by `Reservation::scopeWithQueuePosition()`: one correlated subquery that
counts the book's `waiting` reservations with a lower id. Ids are handed out in
the order reservations were made, so this is first come, first served, and it
is the same order `ReturnBook` promotes in.

Storing it would mean renumbering every later reservation whenever anybody left
the queue — on every cancellation, expiry, promotion and fulfilment — and any
missed path would leave the queue quietly wrong. Deriving it means there is
nothing to keep in step.

A reservation that is not `waiting` has **no** place in a queue, so the scope
returns `null` for it rather than the number it would have had. A `ready`
reservation is not in the queue any more; a copy is already waiting at the desk
for it.

### Cancelling a reservation

Enforced in one place: `App\Actions\CancelReservation`. Two entry points:

- `DELETE /my/reservations/{reservation}` (`my.reservations.destroy`);
- the GraphQL `cancelReservation(reservationId: ID!)` mutation.

A reservation that is already `fulfilled`, `expired` or `cancelled` cannot be
cancelled (`ReservationAlreadyFinished`): there is nothing left to give up.
The reservation is re-read under a row lock before that is decided, so a model
loaded a moment earlier does not count.

**What happens to the copy.** Cancelling a `waiting` reservation only removes a
member from a queue and touches no copy. Cancelling a `ready` one gives back a
copy that is being kept at the desk, and that copy must go somewhere:

- **Somebody else is waiting.** The next member in line is promoted exactly as
  a return promotes: `ready`, `copy_id` set to that copy, `notified_at` now,
  `expires_at` 3 days out. The copy **stays `on_hold`** — it moves from one
  member's hold to the next, and never touches the shelf in between.
- **Nobody is waiting.** The copy becomes `available` and goes back on the
  shelf.

That is the same decision a return makes, so it is **the same code**:
`App\Actions\PromoteNextReservation`, which `ReturnBook` and
`CancelReservation` both call. It was extracted from `ReturnBook` for this
step rather than copied, because two implementations of "who gets this copy
next" would be free to drift apart, and a copy quietly shelved while somebody
is still queueing for it is exactly the sort of bug nobody notices.

### Who may cancel

| Who | Ability | Where |
| --- | --- | --- |
| The member who placed it | `ReservationPolicy::cancel` | member route, GraphQL |
| Staff, for any member | `ReservationPolicy::cancel` | the same route |

Unlike renewing, staff are **not** given a separate ability here. Cancelling a
reservation takes nothing from the member that a librarian could not already
do at the desk, and it has no rule for staff to be exempt from, so one ability
covers both. Member A cancelling member B's reservation gets 403 on the web
route; over GraphQL, a reservation that does not exist and one that is not
theirs produce the same "unauthorized" error, so ids cannot be probed.

### Messages

Each refusal is its own exception under `App\Exceptions`, all extending
`ReservationRefused`. The message is translated into the language of the
**person who asked**, because they are the one reading it. The strings are in
`lang/en.json` and `lang/fil.json`. A refusal appears as an error on `book`
when reserving and on `reservation` when cancelling.

| Rule | Exception |
| --- | --- |
| Already reserved this book | `AlreadyReservedThisBook` |
| Already has this book on loan | `AlreadyHasThisBookOnLoan` |
| A copy is available to borrow | `CopyAvailableToBorrow` |
| Overdue loan | `ReservationMemberHasOverdueLoan` |
| Unpaid fine | `ReservationMemberHasUnpaidFine` |
| Reservation limit | `ReservationLimitReached` |
| Already fulfilled, expired or cancelled | `ReservationAlreadyFinished` |

## Known gaps

- **`can_renew` costs up to 2 queries per loan on `/my/loans`.** Every loan in
  the list asks `RenewLoan::refusalFor()`, which may query for a competing
  reservation and for an unpaid fine. A full page of 10 loans can therefore add
  up to 20 queries beyond the ones that load the page. It is correct but it
  does not scale with page size. Phase 7 (performance): work the two checks out
  for the whole page at once, or carry them on the query that loads the loans.
- **No staff renewal over GraphQL, no desk page for it.** Staff renew through
  `POST /desk/loans/{loan}/renew`; there is no desk screen for it yet.

- **Nothing expires a ready hold.** A reservation that becomes `ready` is given
  an `expires_at` 3 days out, and nothing ever reads it. The copy stays
  `on_hold` for that member indefinitely, so an uncollected hold blocks the
  copy and everyone behind them in the queue until somebody cancels it by hand.
  The `expired` status exists and no code ever sets it. This needs a scheduled
  task that expires lapsed holds and promotes the next member, and it is the
  largest gap in the reservation lifecycle.
- **No "reserve" rule about who is at the front.** `ReserveBook` refuses when a
  copy is `available`, telling the member to borrow it instead. Nothing stops a
  different member walking in and borrowing that copy first, which is correct
  (a shelf copy is first come, first served) but means a member who was told
  "borrow it instead" may find it gone. Whether that deserves a "queue anyway"
  option is a product decision; see the note in the step report.
- **No admin UI for a book's replacement cost.** The `/admin/books` routes and
  pages were never built, so there is nowhere in the application to set
  `books.replacement_cost`. Until they exist the per-book fine cap can only be
  set by a seeder or in tinker, and every other book is capped at the
  `default_replacement_cost` fallback (500).
