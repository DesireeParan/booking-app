# Reserving a book

## What it is

A member joins the queue for a **title** when no copy is on the shelf. They are
not promised any particular copy — they are promised the next one that comes
free, in the order people queued. When one does, it is set aside for them at
the desk for three days and they are emailed.

A reservation is a claim on a _future_ loan, which is why most of its rules
mirror the borrowing rules: if a member could not borrow the book today, there
is no point letting them queue for it.

## Trigger

Started by **the member themselves**, always. Two entry points, both calling
[`App\Actions\ReserveBook`](../../app/Actions/ReserveBook.php):

| Entry point     | Route / operation                              | Authorized by     |
| --------------- | ---------------------------------------------- | ----------------- |
| The book's page | `POST /books/{book}/reserve` (`books.reserve`) | `auth` middleware |
| GraphQL         | `reserveBook(bookId: ID!)`                     | `@guard`          |

**Neither entry point takes a member argument.** The member is always
`$request->user()` or the token's owner, so nobody can queue on somebody
else's behalf, and there is no staff route for it. A guest posting to the web
route is sent to the login page.

## The walkthrough

One transaction throughout.

**1. Lock every copy of the book, before checking anything.**

```php
$copies = BookCopy::query()
    ->where('book_id', $book->getKey())
    ->orderBy('id')
    ->lockForUpdate()
    ->get();
```

This is the subtlest lock in the application and it exists for a reason that is
not local to this action. `RenewLoan` locks the loan's copy row. A reservation
does not touch that row by itself, so without a shared lock a renewal would not
wait for a reservation and would not see it until it committed — **a member
could renew a book somebody queued for a moment earlier, and both operations
would succeed.** Locking the book's copies here puts the two actions on the
same rows, so one waits for the other. See
[process/renew.md](renew.md#the-walkthrough) for both orderings.

Two details are deliberate:

- **Every copy, not one.** A reservation is for a title, so no single row
  stands for it.
- **Ordered by id.** Two transactions touching the same book's copies take the
  rows in the same order and so cannot hold one each and wait on each other.

The rows come back from the same query that locks them, so the availability
check in step 3 reads the copies _as they are under the lock_ rather than as
some earlier query saw them.

**2. Lock the member.** The copy locks stop a reservation racing a renewal.
They do nothing about one member placing two reservations for two _different_
books at the same instant, each passing the limit check — those two
transactions lock different books' copies and never meet. Locking the member
closes that gap, exactly as `BorrowBook` does for its own limit.

The order is copies, then member: the same order `BorrowBook` uses, so the two
cannot deadlock.

> This member lock is real and load-bearing, and until this document was
> written it was recorded only in the code. See
> [known-gaps.md](../known-gaps.md#documentation-that-disagreed-with-the-code).

**3. Check the rules, in this order.** The first failure refuses and nothing is
written.

1. **Already queueing for this book?** → `AlreadyReservedThisBook`. One member,
   one place in a queue.
2. **Already has this book out on loan?** → `AlreadyHasThisBookOnLoan`. Any
   copy of the title counts. They have the book; there is nothing to queue for.
   A loan they have already returned does not count.
3. **Is a copy on the shelf right now?** → `CopyAvailableToBorrow`. They should
   borrow it rather than queue for it. Only `available` counts — a copy that is
   on loan, on hold, lost or damaged is not one they could walk out with. Read
   from the locked rows, so it cannot disagree with the lock.
4. **Has an overdue loan?** → `ReservationMemberHasOverdueLoan`. Same
   definition and same scope `BorrowBook` uses.
5. **Has an unpaid fine?** → `ReservationMemberHasUnpaidFine`. A paid one does
   not block.
6. **Already holds 3 live reservations?** → `ReservationLimitReached`.

**4. Create the reservation.**

```php
Reservation::create([
    'status'      => ReservationStatus::Waiting,
    'copy_id'     => null,    // nothing is being kept for them yet
    'notified_at' => null,
    'expires_at'  => null,
]);
```

All three nullable columns start empty, and that is the whole meaning of
`waiting`: a place in a queue and nothing more. The reservation becomes `ready`
only when a copy is handed to it, by
[a return](return.md), [a cancellation](cancel.md) or
[an expiry](expire-hold.md).

### Why the limit is 3

It matches `max_active_loans`. A reservation is a claim on a future loan, so a
member who may only have 3 books out gains nothing from queueing for a fourth —
they could not collect it without returning something first. What they _would_
do is hold a place in a queue they cannot clear, ahead of members who could
take the book now. Tying the two numbers together keeps the queue made of
people who can actually borrow.

Only **live** reservations count (`waiting` or `ready`). `fulfilled`, `expired`
and `cancelled` ones are history and count for nothing, so this limits what a
member is _holding_, never how many books they have ever reserved.

### The queue position is derived, never stored

A member's place in the queue is **not a column**. It is counted when read, by
`Reservation::scopeWithQueuePosition()`: one correlated subquery counting the
book's `waiting` reservations with a lower id, attached to the SELECT that
fetches the page. A page of ten reservations is still one query.

Storing it would mean renumbering every later reservation whenever anybody left
the queue — on every cancellation, expiry, promotion and fulfilment — and any
missed path would leave the queue quietly wrong. Deriving it means there is
nothing to keep in step. This is also one of the three divergences that
motivated the Action-class structure: the position was once computed separately
by each door, and the two did not count the same rows. See
[architecture.md § Why this structure exists](../architecture.md#why-this-structure-exists).

A reservation that is not `waiting` has **no** place in a queue, so the scope
returns `null` rather than the number it would have had — a `ready` reservation
is not queueing any more; a copy is already waiting at the desk for it.

## Every refusal

All extend `App\Exceptions\ReservationRefused`. The message is translated for
the **person who asked**, because they are the one reading it. A refusal
appears as an error on `book`.

| Exception                                                                                     | Fires when                                     |
| --------------------------------------------------------------------------------------------- | ---------------------------------------------- |
| [`AlreadyReservedThisBook`](../../app/Exceptions/AlreadyReservedThisBook.php)                 | They already have a live reservation for it    |
| [`AlreadyHasThisBookOnLoan`](../../app/Exceptions/AlreadyHasThisBookOnLoan.php)               | They have a copy of it out right now           |
| [`CopyAvailableToBorrow`](../../app/Exceptions/CopyAvailableToBorrow.php)                     | A copy is on the shelf                         |
| [`ReservationMemberHasOverdueLoan`](../../app/Exceptions/ReservationMemberHasOverdueLoan.php) | Any loan of theirs is overdue                  |
| [`ReservationMemberHasUnpaidFine`](../../app/Exceptions/ReservationMemberHasUnpaidFine.php)   | Any fine of theirs is unpaid                   |
| [`ReservationLimitReached`](../../app/Exceptions/ReservationLimitReached.php)                 | They already hold `max_reservations` live ones |

## What else it sets off

**Nothing at the moment of reserving.** No event, no notification — joining a
queue is not news, and the member can see their position on
`/my/reservations` immediately.

What it _does_ do is change the answer to a question other flows ask: from this
moment, [a renewal of that book is refused](renew.md) and a returned copy will
be [promoted to this member](return.md) rather than shelved, in turn.

## The numbers it uses

| Number                           | Value  | Source                                                           |
| -------------------------------- | ------ | ---------------------------------------------------------------- |
| Most live reservations at once   | 3      | `config/library.php` → `max_reservations`                        |
| How long a promoted copy is kept | 3 days | `config/library.php` → `hold_days` (read at promotion, not here) |

## Test coverage

**[`tests/Feature/ReserveBookTest.php`](../../tests/Feature/ReserveBookTest.php)** — 41 tests,
covering both this flow and [cancelling](cancel.md). For reserving: queue
positions (first member is 1, second is 2, and the first is still 1); that the
position is derived rather than stored; every refusal with nothing written;
finished reservations and returned loans not blocking a fresh queue; a copy
that is on hold, lost or damaged not counting as "on the shelf"; only live
reservations counting toward the limit; another member's fine or overdue loan
not blocking this one; refusals worded in the asker's language; both doors;
and that `reserveBook` **always queues the signed-in member, never anyone named
in the request**.

**[`tests/Concurrency/ReserveLockContentionTest.php`](../../tests/Concurrency/ReserveLockContentionTest.php)** (4)
— two real processes: a reservation arriving while the only copy is being
returned, two members reserving one book at once (distinct queue places), and
one member reserving the same book twice at once (one reservation).

**[`tests/Concurrency/RenewLockContentionTest.php`](../../tests/Concurrency/RenewLockContentionTest.php)**
— the renewal-versus-reservation race, both sides real, in both orders, plus
the no-lock control that shows what removing this action's copy lock would do.

### What is not covered

- **A reservation racing a hold expiry.** `ExpireHold` takes the same copy
  lock, so the ordering should hold, but no contention test drives the two
  against each other. This is the clearest remaining hole in the lock testing.
- **The member lock under contention.** One member reserving two _different_
  books at the same instant — the case `lockMember()` exists for — is argued in
  the code but not raced across processes. The same-book race is covered.
- **Any interleaving but the ones staged**, and nothing about deadlocks or
  load.
