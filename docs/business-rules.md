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

| Number                                   | Value   | Where it is set                           |
| ---------------------------------------- | ------- | ----------------------------------------- |
| Most books a member may have out at once | 3       | `config/library.php` → `max_active_loans` |
| Loan period                              | 14 days | `config/library.php` → `loan_period_days` |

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

| Rule                         | Exception              | Form field  |
| ---------------------------- | ---------------------- | ----------- |
| Copy not available           | `CopyNotAvailable`     | `barcode`   |
| Copy held for another member | `CopyOnHoldForAnother` | `barcode`   |
| 3 active loans               | `BorrowLimitReached`   | `member_id` |
| Overdue loan                 | `MemberHasOverdueLoan` | `member_id` |
| Unpaid fine                  | `MemberHasUnpaidFine`  | `member_id` |

## Returning a book

Enforced in one place: `App\Actions\ReturnBook`. The librarian desk
(`POST /desk/loans/{loan}/return`) and the GraphQL `returnBook` mutation both
call it. Only staff may return a loan, enforced by the `role:librarian,admin`
route middleware and by `LoanPolicy::checkIn`.

| Number                                                                   | Value              | Where it is set                                        |
| ------------------------------------------------------------------------ | ------------------ | ------------------------------------------------------ |
| Fine for each calendar day late (library calendar)                       | 10                 | `config/library.php` → `fine_per_day`                  |
| Fallback fine cap, only for a book with no `replacement_cost` of its own | 500                | `config/library.php` → `default_replacement_cost`      |
| How long a promoted copy is kept at the desk                             | 3 days             | `config/library.php` → `hold_days`                     |
| The library's calendar for counting days late                            | Asia/Manila        | `config/library.php` → `timezone` (not `app.timezone`) |
| Price of replacing one book                                              | per book, optional | `books.replacement_cost` (nullable)                    |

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
  `library.timezone` is separate because the _rules_ members experience (what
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

| Rule                                             | Exception                |
| ------------------------------------------------ | ------------------------ |
| Loan already returned                            | `LoanAlreadyReturned`    |
| Copy lost or damaged                             | `CopyCannotBeReturned`   |
| Open loan whose copy is `available` or `on_hold` | `CopyRecordInconsistent` |

## Renewing a loan

Enforced in one place: `App\Actions\RenewLoan`. Three entry points call it and
add no rule of their own:

- the member's own page, `POST /my/loans/{loan}/renew` (`my.loans.renew`);
- the librarian desk, `POST /desk/loans/{loan}/renew` (`desk.loans.renew`);
- the GraphQL `renewLoan(loanId: ID!)` mutation.

| Number                        | Value | Where it is set                       |
| ----------------------------- | ----- | ------------------------------------- |
| Times one loan may be renewed | 1     | `config/library.php` → `max_renewals` |
| Days a renewal adds           | 7     | `config/library.php` → `renewal_days` |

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
   naming a _different_ copy of the book does not count either: that member
   already has a copy set aside and renewing this one takes nothing from them.
5. The borrower has an unpaid fine, on any loan (`RenewalMemberHasUnpaidFine`).
   A paid fine does not block.

When it goes ahead, `due_at` moves by `renewal_days` and `renewals` goes up by one.
Nothing else changes: the copy stays `on_loan`.

### Which date the 7 days are counted from: the current due date

The extension is added to the loan's **current due date**, not to the day the
member asked. A loan due on the 20th and renewed on the 10th is then due on the
27th, not the 17th.

I would defend this to a member as: _renewing never costs you days._ Counted from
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

| Who                                               | Ability                      | Where                            |
| ------------------------------------------------- | ---------------------------- | -------------------------------- |
| The member who borrowed the copy, and nobody else | `LoanPolicy::renew`          | member page, GraphQL `renewLoan` |
| Staff, for any member                             | `LoanPolicy::renewForMember` | desk route                       |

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

| Rule                         | Exception                    |
| ---------------------------- | ---------------------------- |
| Loan returned                | `RenewalLoanReturned`        |
| Renewal limit                | `RenewalLimitReached`        |
| Overdue                      | `RenewalLoanOverdue`         |
| Someone waiting for the book | `RenewalBookIsWanted`        |
| Unpaid fine                  | `RenewalMemberHasUnpaidFine` |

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
also keeps a control test in which a reservation is written by hand _without_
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

| Number                                           | Value  | Where it is set                           |
| ------------------------------------------------ | ------ | ----------------------------------------- |
| Most live reservations a member may hold at once | 3      | `config/library.php` → `max_reservations` |
| How long a promoted copy is kept at the desk     | 3 days | `config/library.php` → `hold_days`        |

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

### Holds that are never collected

Enforced in one place: `App\Actions\ExpireHold`, driven by the scheduled
`library:expire-holds` command.

A reservation that becomes `ready` has one physical copy set aside at the desk
for one member. If that member never comes in, the copy is theirs forever
unless something takes it back — and everybody queued behind them waits on a
book sitting on a shelf behind the counter. Expiry is what ends that.

**A hold lasts whole calendar days, not a number of hours.** `expires_at` is a
timestamp, because a promotion writes "now plus `hold_days`" and "now" is a
moment, but it is **read as naming a day**. The hold is good for the whole of
the day that timestamp falls on, measured on the library's own clock
(`config/library.php` → `timezone`), and lapses when the next library day
begins.

This is the same measure as [overdue](#what-overdue-means) and the same as a
late fine, and it is deliberate. Every other rule this library states to a
member counts calendar days, so a hold that counted 72 actual hours would be
the one exception. It would also be indefensible at the desk: a hold granted at
2:30pm on Monday would lapse at 2:30pm on Thursday, and a member who came in at
4pm on Thursday would be told their three-day hold had run out — on its third
day, during opening hours, while they were standing there. Reading the
timestamp as a day means the member always gets at least the full
`hold_days`, and never loses the copy part-way through one of them.

**What happens to the copy.** Exactly what a cancellation does, through
exactly the same code (`App\Actions\PromoteNextReservation`):

- **Somebody else is waiting.** The next member in line is promoted: `ready`,
  `copy_id` set to that copy, `notified_at` now, `expires_at` 3 days out. The
  copy **stays `on_hold`** and never touches the shelf in between.
- **Nobody is waiting.** The copy becomes `available` and goes back on the
  shelf.

An uncollected hold and a cancelled one are therefore indistinguishable from
the queue's point of view, which is the intent: the next member should not have
to care _why_ the copy came free.

**What happens to the member.** The reservation becomes `expired` and that is
the end of it. They do **not** go to the back of the queue, and they are not
re-queued at all.

The alternative — quietly re-queueing them at the back — was rejected. It would
mean a member who had stopped wanting the book kept a place in a queue of
people who do, and nothing would ever remove them: they would lapse, re-queue,
be promoted, lapse again, and hold the front of the queue up for one hold
period every time around. It would also take a decision that is the member's to
make. A member who still wants the book can reserve it again in one click, and
then they are in the queue because they chose to be, with a place they can see
on `/my/reservations`. The rule a librarian can state plainly is: _if you do
not collect it within three days, the copy goes to the next person and you keep
your place in no queue._ That is the version worth defending at the desk.

Nothing about this is a punishment: an expired reservation blocks nothing. It
does not count against `max_reservations` (only `waiting` and `ready` do), and
the member may reserve the same book again immediately.

**When it runs.** `library:expire-holds`, daily at **00:30 on the library
clock** (`routes/console.php`). The time follows from the rule rather than
being a preference:

- A hold can only have run out once a new library day has begun, so there is
  nothing to expire before midnight. Running just after it is the soonest the
  command can do any work.
- Every minute after that is a minute a copy sits behind the counter that
  somebody else could be reading, so there is no reason to run it later.
- It is the only hour at which no member can be surprised. A member whose hold
  ends today keeps the copy through the whole of today and can collect it at
  any hour; the hold is only ever taken away overnight, when the library is
  shut and nobody is on their way in. An afternoon run would take a book from
  somebody part-way through the last day they were promised.

The half hour past midnight is slack, so the run is unambiguously inside the
new library day even if the server's clock is slightly out.

**What the command guarantees.** It is written to be driven by a scheduler that
nobody is watching, so:

- **Each reservation is its own transaction.** One hold is one short
  transaction, never one long one across the whole batch, so the row locks are
  held briefly and the desk is never blocked behind the nightly run.
- **One failure does not stop the rest.** A reservation that raises is logged
  and counted as failed, and the loop moves on. The command exits non-zero so
  the failure is visible, but the holds it did expire stay expired.
- **Running it twice is safe.** Every reservation is re-read under its lock
  inside `ExpireHold`, which refuses anything that is no longer `ready` or has
  not actually lapsed. A second run finds the first run's work and skips it, so
  no copy is ever released twice. The same check covers the real race: a member
  collecting their hold at the moment the command runs either gets the book or
  does not, never both.
- **It logs what it did**: how many expired, how many copies were passed to the
  next member, how many were skipped, how many failed. Skips are counted
  separately from failures, so a clean repeat run reads as clean.

`ExpireHold` **refuses** rather than quietly doing nothing when asked to expire
a hold it must not. Every caller here is a program, not a person, and a silent
no-op would make "already done" look identical to "just done" — the one
confusion that could release a copy twice.

### Who may cancel

| Who                      | Ability                     | Where                 |
| ------------------------ | --------------------------- | --------------------- |
| The member who placed it | `ReservationPolicy::cancel` | member route, GraphQL |
| Staff, for any member    | `ReservationPolicy::cancel` | the same route        |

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

| Rule                                    | Exception                         |
| --------------------------------------- | --------------------------------- |
| Already reserved this book              | `AlreadyReservedThisBook`         |
| Already has this book on loan           | `AlreadyHasThisBookOnLoan`        |
| A copy is available to borrow           | `CopyAvailableToBorrow`           |
| Overdue loan                            | `ReservationMemberHasOverdueLoan` |
| Unpaid fine                             | `ReservationMemberHasUnpaidFine`  |
| Reservation limit                       | `ReservationLimitReached`         |
| Already fulfilled, expired or cancelled | `ReservationAlreadyFinished`      |

`ExpireHold` is the exception to all of this. Its refusal, `HoldNotExpirable`,
does **not** extend `ReservationRefused` and carries no translated message,
because nobody ever asks for a hold to expire: the scheduler simply notices
that one has, and the only reader is a log. Translating it for an actor there
is no actor for would be pretending it is a message to somebody.

## Notifications

A member is told, by email, when something happens to a book of theirs. This
is what makes the hold rules fair rather than merely correct: `expires_at`
starts counting the moment a reservation is promoted, so a hold the member was
never told about is a hold they can only lose.

How to see mail locally, run the queue and deal with failures is in
[queues-and-mail.md](queues-and-mail.md).

### The events

Every domain event is fired from an **action**, never from a controller or a
GraphQL mutation, because an action is the one place a rule lives and both
entry points call it. A rule that fired from a controller would be a rule the
API did not have.

| Event              | Fired by                 | Means                                                  | Triggers                                      |
| ------------------ | ------------------------ | ------------------------------------------------------ | --------------------------------------------- |
| `BookBorrowed`     | `BorrowBook`             | A copy was lent to a member                            | `LoanReceiptNotification` to the borrower     |
| `BookReturned`     | `ReturnBook`             | A copy came back over the desk                         | nothing yet                                   |
| `ReservationReady` | `PromoteNextReservation` | A copy is being kept for the member who waited longest | `ReservationReadyNotification` to that member |
| `HoldExpired`      | `ExpireHold`             | A member's uncollected hold lapsed                     | `HoldExpiredNotification` to that member      |

`ReservationReady` is fired from `PromoteNextReservation` and **not** from its
three callers, and that is the point of having extracted that action at all. A
copy comes free from a return, a cancellation and an expiry; all three release
it through that one place, so firing there means every promotion reaches its
member whichever of the three caused it. Firing from each caller instead would
have been three chances to forget one — and the member left unnotified would
be the member whose hold clock had just started.

One expiry therefore produces **two** notifications to two different people:
the member who lost the hold gets `HoldExpiredNotification`, and the member who
gains the copy gets `ReservationReadyNotification`. That is intended.

`BookReturned` has no listener today. It is fired anyway, because the return is
the counterpart of the borrow and something that wants to react to it (a
receipt, a "thanks, here is your fine" message, a report) should not have to
change `ReturnBook` to do so.

### Nothing is sent for work that did not happen

Every event implements `Illuminate\Contracts\Events\ShouldDispatchAfterCommit`.
The actions dispatch inside their transaction; Laravel's dispatcher holds the
event on the transaction manager and only runs the listeners once that
transaction commits.

So a promotion that is rolled back — a deadlock, a later failure, the request
dying — notifies nobody. **A member is never emailed about a hold that does not
exist.** This cannot be checked with `Event::fake()`, because the fake
dispatcher records a dispatch immediately and so replaces the very mechanism
being tested; `NotificationsTest` uses a real listener and counts calls.

### The member's own language

Every notification is queued (`ShouldQueue`), so a slow or unreachable mail
server never slows down the desk.

A queued job has **no request, no session and no browser**, so the usual way
this application picks a language — the `SetLocale` middleware, reading the
request — is not available. The language comes from the member's own record
instead: `User` implements `Illuminate\Contracts\Translation\HasLocalePreference`
and returns `users.locale`, and Laravel's notification sender wraps each send
in that locale.

This is the one place in the application where the language is the
**recipient's** rather than the **actor's**. A refusal message is translated
for whoever asked, because they are the one reading the error. A notification
is translated for whoever receives it: a librarian working in English who
returns a book causes a Filipino member to be emailed in Filipino.

Strings are in `lang/en.json` and `lang/fil.json`, as everywhere else.

### What each message says

- **`LoanReceiptNotification`** — title, copy barcode, due date.
- **`ReservationReadyNotification`** — title, copy barcode, and the day to
  collect by.
- **`HoldExpiredNotification`** — which book, that it has gone to the next
  member, and that they are **not** re-queued and must reserve again if they
  still want it.
- **`LoanDueSoonNotification`** — title, copy barcode, the due date, and that
  renewing may be possible. Deliberately says nothing about fines: nothing is
  owed yet, and leading with a threat turns a courtesy into a demand. See
  [Due-soon reminders](#due-soon-reminders).
- **`OverdueNoticeNotification`** — title, copy barcode, the due date, how
  many days overdue, **the fine so far and the daily rate**, and that an
  overdue book also blocks borrowing and reserving. See
  [Overdue notices](#overdue-notices).

The last two are sent by scheduled commands rather than by a domain event,
because nothing _happens_ at the moment a loan becomes due or overdue: no
action runs, no member or librarian does anything. The passage of time is the
trigger, so a clock has to go looking. Everything else about them — queued,
both channels, the recipient's language, the library clock — is the same.

**Dates in email are written on the library clock**
(`config('library.timezone')`), not in UTC. A due date and a collect-by date
are the dates the rules are actually enforced against ([overdue](#what-overdue-means),
`ExpireHold::hasLapsed()`), and a member told a different day from the one they
are judged by has been misled. A hold stored as 16:30 UTC Thursday is Friday in
Manila; printing the UTC date would tell that member to come a day early.

### Both channels

Each notification goes to `mail` and to `database`. The database row is for a
future in-app notifications page: building it later needs data that exists
now, and adding the channel costs one line.

The stored payload holds the **parts** (title, barcode, dates) and not a
rendered sentence, because a stored row is read later — possibly after the
member has switched language — so the page translates at render time.

Laravel queues one job per channel. That split is useful: a mail server being
down costs the member the email, not the record.

### When sending fails

Covered fully in [queues-and-mail.md](queues-and-mail.md). The rule that
matters here:

**A failed notification never undoes the business action.** The loan is still
borrowed, the hold is still promoted, the copy has still moved. The events are
deferred until commit, so a notification is only ever queued for work that is
already permanent, and the sending then happens in a worker, in another
process, with no transaction left to roll back. Three attempts, 1, 5 and 15
minutes apart (`App\Notifications\Concerns\RetriesQuietly`), then `failed_jobs`.

### Sent at most once per promotion

`ReservationReadyNotification` is the message the whole hold rule rests on:
`expires_at` starts counting at promotion, so a member who is not told is
losing a hold they never knew they had. Sending it **twice** is the other
failure, and until now nothing prevented it. A redelivered or retried job that
re-ran the action which promoted a member would send a second "your book is
ready" for the same hold, and the member has no way to tell whether that means
one copy or two.

`reservations.notified_at` now means what its name says: **the moment this
member was told**. It is written by `NotifyMemberOfReadyHold`, the listener
that does the telling, with a conditional update:

```sql
update reservations set notified_at = now()
 where id = ? and notified_at is null
```

If that matches zero rows, somebody has already told this member and nothing
is sent. **The database arbitrates, not the application.** A read followed by
a write ("has this member been notified?") would leave a gap between the two
that two workers could both pass through; one statement has no gap.

It previously held the moment of _promotion_, written by
`PromoteNextReservation` and read by nobody — a record of one thing wearing
the name of another, which is exactly why the duplicate was possible: there
was nothing for a second send to check itself against. The hold clock is
unaffected, because that was always a different column: `expires_at` is still
set at promotion, which is when the copy starts being held.

The claim is **per promotion, not per member**. A member whose hold lapses and
who then reserves the same book again gets a new `reservations` row with a
null `notified_at`, and is told again when that one is promoted. That is
right: it is a different hold.

#### A failed send hands the claim back

Claiming before sending makes a duplicate impossible and, by itself, makes a
**miss** possible: if the send then fails for good, the column still says
"told" and nothing will ever try again.

For this message that is the worse failure of the two, and not by a little.

- A **duplicate** is two emails about one book. The member is briefly confused
  about whether there are two copies, looks at `/my/reservations`, and sees
  one hold.
- A **miss** is a member who is never told at all. `expires_at` is already
  running against them, so the hold lapses uncollected, and under
  [Holds that are never collected](#holds-that-are-never-collected) they are
  **not put back in the queue**. They lose the copy _and_ their place in line,
  with no warning, and nothing in the application records that they were never
  reached.

So `ReservationReadyNotification` releases the claim when the job gives up
(`App\Notifications\Concerns\ReleasesItsClaim`, implementing the `failed()`
method Laravel's queue calls on a notification whose job has exhausted its
attempts). `notified_at` goes back to null, and the member can be told late
rather than never.

Three details are deliberate:

- **It fires only after the last attempt.** The three retries in
  `RetriesQuietly` happen first, so a mail server that is merely restarting is
  ridden out without the claim moving at all. A claim released between
  attempts would let a second worker send while the first was still trying.
- **Only the `mail` channel releases.** Laravel queues one job per channel.
  The database row is for an in-app page nobody has built yet; the email is
  what reaches a member who is not looking at the site. Mail failing while the
  row was written _is_ a member who was never told, and is worth retrying even
  though the retry writes a second row. The reverse is not.
- **It releases only while the hold is still `ready`.** A reservation that has
  since expired or been cancelled has nothing left to tell anybody about, and
  clearing its column would arm a "your book is ready" for a copy that has
  moved on.

#### What it still does not protect against

**A process killed outright.** The release is itself code running in the
worker, so a `SIGKILL`, an OOM kill, a power cut or an evicted container
between the claiming `UPDATE` and the job being committed to the queue runs
neither the send nor the release. The row says notified, no job exists, and
that member is never told. The window is small — one `UPDATE` and one job
insert — but it is not zero.

Nothing here closes it, and nothing cheap does. The honest options are:

- **A reconciliation pass**: a scheduled command that looks for rows claimed
  more than a few minutes ago with no matching `notifications` row and no job
  on the queue, and re-arms them. This is the real fix and it is not
  expensive, but it needs a reliable way to ask "is there still a job for
  this", which the database queue driver can answer and others cannot.
- **Transactional enqueueing**: claim and enqueue in one transaction, so a
  kill rolls back both. The queue connection would have to be the same
  database — it is today (`QUEUE_CONNECTION=database`) — which buys
  correctness at the cost of tying the queue driver to the business rule.

Both are deferred rather than rejected; see [Known gaps](#known-gaps).

It also does not protect against two _different_ promotions of the same member,
which is correct (see above).

## Reminders and notices

Two scheduled commands reach members about loans rather than reservations. The
full timetable, and how to watch it run, is in
[queues-and-mail.md](queues-and-mail.md#the-daily-schedule).

### Due-soon reminders

`library:send-due-reminders` reminds a member the day before a loan falls due.

**One day, not a week.** `library.reminder_days_before` is 1. The reminder
exists to be acted on, and the only two things a member can do about it —
bring the book back, or renew it — both need a day in hand, not seven. Told a
week ahead they would file it and forget it; told on the morning it is due
the message arrives at the same time as the deadline and saves nobody a fine.

**Counted on the library's calendar**, `config('library.timezone')`, the same
calendar that decides whether a loan is [overdue](#what-overdue-means) and
what a day late costs. A reminder counted on UTC would reach a third of the
library's members on the wrong day.

The window is a **whole library day**, not a moment (`Loan::scopeDueSoon()`).
A loan due at 9am tomorrow and one due at 11pm tomorrow are both due tomorrow;
a reminder that caught only one of them would be a rule that quietly depended
on the hour a book happened to be lent.

Only active loans are reminded: not returned, and not already overdue. The
second falls out of the dates rather than needing a filter — an overdue loan
is due strictly _before_ the start of today, and a due-soon loan is due at or
after the start of tomorrow, so the two can never be the same loan. A member
with an overdue book is hearing from `library:send-overdue-notices` instead,
and does not also need to be told it is "due soon".

#### Once per loan, ever

A member gets **one** due-soon reminder per loan, however many times the
command runs. `loans.due_reminder_sent_at` is claimed before anything is sent,
by the same kind of conditional update the hold notification uses:

```sql
update loans set due_reminder_sent_at = now()
 where id = ? and due_reminder_sent_at is null
```

Zero rows matched means somebody else got there first, and nothing is sent.

**What it costs: one nullable column on `loans`, and one UPDATE per loan in
the batch.** The column is the price of idempotence; the alternative — asking
the `notifications` table whether a row of this type exists for this loan —
costs a query instead of an update, is a read-then-write with a gap in the
middle, and ties a business rule to a table whose rows exist for a future
in-app page.

**This claim is not handed back when the send fails**, and that is the one
place this message differs from the other two. The reasoning is about what a
miss costs the member:

- Nothing runs down against a member who misses a due-soon reminder. No clock,
  no queue place, no money. The book is not due yet and they still have the
  whole of the next day to act. Compare the ready-to-collect message, where
  silence costs them the copy and their place in the queue, and the overdue
  notice, where silence costs them ₱10 a day.
- Releasing would achieve almost nothing mechanically anyway. The command runs
  once a day and selects loans due _tomorrow_; by the next run this loan is
  due **today** and no longer matches, so a released claim would never be
  picked up. Making a retry meaningful would mean widening the window to
  include loans due today — which is precisely the message
  `reminder_days_before` exists to avoid sending.

A reminder that fails for good is therefore one that member does not get. It
is in `failed_jobs` like any other, where an operator can see it and retry it
by hand if they judge it worth it.

A **renewal does not re-arm it.** The column is set once and never cleared, so
a member who renews and then approaches the new due date is not reminded
again. That is the honest reading of "one reminder per loan": a member who
renewed chose their new date deliberately, days ago, and does not need telling
what they just decided. It is a judgement call rather than an obvious truth,
and the test `a renewal does not re-arm the due-soon reminder` exists so that
changing it is a decision rather than an accident.

### Overdue notices

`library:send-overdue-notices` tells a member a loan is overdue and what it
has cost so far. Which loans are overdue is `Loan::scopeOverdue()` — the one
definition the badge, the renewal refusal, the borrow refusal and the fine all
share.

#### Repeated, every three days — and why

**The notice repeats.** A member is told the day a loan goes overdue, then
every `library.overdue_notice_interval_days` (3) it is still out.

The case against repeating is real: nobody wants to be nagged, and a library
that emails every morning teaches its members to filter it. The case for it is
stronger here, and it is **the fine**. An overdue book is not a static fact
that the member either knows or does not; it is a bill that grows by ₱10 every
single day until the book comes back. A single notice that is missed — filed,
filtered, sent to an address the member no longer reads — costs that member
real money for weeks, and the first they hear of it is a number at the desk.
An overdue loan also silently blocks them from borrowing or reserving anything
else, so a member who never saw the notice experiences the library as simply
broken.

Three days is the interval chosen to defend to a member: often enough that the
fine cannot run away unseen (three days is ₱30, not ₱300), rare enough that it
is a reminder rather than a dunning campaign. A member who comes back on the
first notice hears from us once.

This is **not** the same choice as the due-soon reminder, which is sent once,
and the difference is the point. Before the due date nothing is at stake, so
one message is a courtesy and a second would be nagging. After it, money is
accruing, and silence is the thing that costs the member.

#### What stops it sending twice in one day

`loans.overdue_notice_sent_at` holds when the **last** notice went out, and
the claim is conditional on it being null or older than the interval:

```sql
update loans set overdue_notice_sent_at = now()
 where id = ? and (overdue_notice_sent_at is null
                   or overdue_notice_sent_at <= <interval ago>)
```

Unlike the due-soon column this one is rewritten on every notice, because here
it is the clock the interval is measured from rather than a one-time flag.
Running the command twice in a day sends one notice; two workers racing cannot
both win.

**A send that fails for good hands this claim back.** This is a message about
money that is still accruing, so a member who does not hear keeps paying.
`OverdueNoticeNotification` clears `overdue_notice_sent_at` from its `failed()`
method, which puts the loan back in **tomorrow's** batch rather than making it
wait out the full three days from a notice that never arrived. A failed send
costs the member a day, not an interval.

As with the hold notification, it releases only on the `mail` channel and only
while the book is still out: a loan returned since the notice was queued has
nothing left to chase.

The hole that remains is the same one — a worker killed outright runs neither
the send nor the release — and here the cost is smallest of the three, because
the next interval picks the loan up regardless. That is part of why repeating
is the safer design.

#### The fine comes from `CalculateLateFine`

The amount in the email is produced by `App\Actions\CalculateLateFine`, the
same action `ReturnBook` uses to charge the fine at the desk. There is no
second implementation, and that is not tidiness: a notice that worked the sum
out for itself would have its own idea of which calendar a day falls on and
its own idea of the replacement-cost cap, and the first anyone would know of
the disagreement is a member standing at the counter with a printed email
quoting a different number from the till.

The cap matters in this message in particular. A book sixty days overdue has
not accrued ₱600 if the book itself costs ₱120 to replace; the notice says
₱120, because that is what the member will actually pay.

The figure is explicitly **"so far"**, and the message says the daily rate as
well, because a running total read as a final bill surprises the member twice.
The stored `notifications` row keeps `fine_so_far` as it was when the notice
was sent — it is a record of what the member was told, and recomputing it when
a future in-app page renders it would defeat the point of having sent it.

## Known gaps

- **`can_renew` costs up to 2 queries per loan on `/my/loans`.** Every loan in
  the list asks `RenewLoan::refusalFor()`, which may query for a competing
  reservation and for an unpaid fine. A full page of 10 loans can therefore add
  up to 20 queries beyond the ones that load the page. It is correct but it
  does not scale with page size. Phase 7 (performance): work the two checks out
  for the whole page at once, or carry them on the query that loads the loans.
- **No staff renewal over GraphQL, no desk page for it.** Staff renew through
  `POST /desk/loans/{loan}/renew`; there is no desk screen for it yet.
- **There is no in-app notifications page.** Every notification is written to
  the `notifications` table as well as emailed, so the data is there, but
  nothing renders it: a member who misses the email has only
  `/my/reservations`. See [Notifications](#notifications).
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
- **A claim can be lost to a process killed outright.** Every message that
  must not be sent twice marks its row as notified _before_ handing the
  notification to the queue. A send that fails normally now hands that claim
  back (`Concerns\ReleasesItsClaim`), but a `SIGKILL`, an OOM kill or an
  evicted container between the claiming `UPDATE` and the job insert runs
  neither the send nor the release: the row says sent, no job exists, that
  member is never told. **Nothing currently detects this.** The two real fixes
  are a reconciliation pass over stale claims with no matching notification,
  or enqueueing inside the claiming transaction (possible only while the queue
  lives in the same database, as it does today). Both are deferred, not
  rejected; see
  [What it still does not protect against](#what-it-still-does-not-protect-against).
- **A due-soon reminder that fails for good is never retried.** Unlike the
  other two messages this claim is deliberately not released, because nothing
  runs down against the member and the next daily run would no longer match
  the loan anyway. A member whose reminder lands in `failed_jobs` simply does
  not get one unless an operator retries it by hand. The reasoning is under
  [Once per loan, ever](#once-per-loan-ever); whether it is worth widening the
  window to make a retry possible is a product decision.
- **Nothing reminds a member a second time before a due date.** One reminder
  per loan, and a renewal does not re-arm it, so a member who renews on the
  strength of the reminder and then forgets again hears nothing until the book
  is overdue. Whether a renewed loan deserves its own reminder is a product
  decision rather than an oversight; the current rule is recorded under
  [Due-soon reminders](#due-soon-reminders).
- **Overdue notices never stop.** A loan that is never returned is notified
  every three days indefinitely, even once the fine has hit the
  replacement-cost cap and stopped growing — at which point the notice repeats
  the same number forever. A real library escalates at some point (a final
  notice, then a bill for the replacement, then the account is suspended);
  this one does not, because none of that machinery exists yet.
- **The fine in an overdue notice is calculated per notification.** Each one
  calls `CalculateLateFine`, which is correct and cheap for one loan, but a
  batch of a thousand overdue loans is a thousand of those calls plus the
  eager-loaded book behind each. It is not a problem at this library's size
  and would be one at ten times it; the same Phase 7 note that covers
  `can_renew` applies.
