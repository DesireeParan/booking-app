# Returning a book

## What it is

A copy comes back over the desk. Three things have to happen together and
agree with each other: the loan closes, a late fine may be charged, and the
copy goes either to the next member in the queue or back on the shelf. All of
it is one transaction, so a return never half-happens.

This is the flow where **order matters most**, because it is one of the two
places a member is promoted to a held copy. See [the diagram](#the-order-of-events).

## Trigger

Started by **staff only**. Two entry points, both calling
[`App\Actions\ReturnBook`](../../app/Actions/ReturnBook.php):

| Entry point     | Route / operation                                      | Authorized by                                                   |
| --------------- | ------------------------------------------------------ | --------------------------------------------------------------- |
| The return desk | `POST /desk/loans/{loan}/return` (`desk.loans.return`) | `role:librarian,admin` middleware **and** `LoanPolicy::checkIn` |
| GraphQL         | `returnBook(loanId: ID!)`                              | `@guard` + `@canModel(ability: "checkIn")`                      |

## The walkthrough

One transaction throughout.

**1. Lock the copy, then re-read the loan.**

```php
$copy       = BookCopy::query()->whereKey($loan->book_copy_id)->lockForUpdate()->firstOrFail();
$lockedLoan = Loan::query()->whereKey($loan->getKey())->lockForUpdate()->firstOrFail();
```

**The copy is locked first, and that is the lock that matters.** Everything
that moves a copy between members — a borrow, a renewal, a cancellation, an
expiry — takes the copy's row lock. Taking it here is what orders a return
against all of them. Locking only the loan would not do: a reservation joining
the queue never touches the loan row, so a renewal and a reservation could both
succeed with no one waiting on the other.

Two desks scanning the same loan at the same moment therefore take turns, and
the second finds the loan already returned.

**2. Refuse if anything is wrong.** Nothing is written on a refusal.

1. The loan already has a `returned_at` → `LoanAlreadyReturned`.
2. The copy is `lost` or `damaged` → `CopyCannotBeReturned`. A plain return
   never silently overwrites those states; recording a copy as lost is a
   separate action that does not exist yet.
3. The copy is `available` or `on_hold` while this loan is still open →
   `CopyRecordInconsistent`. That combination is corrupt data: the library
   believes the copy is on a shelf while its loan says it is out. It is
   **reported, not repaired**, because quietly overwriting it would destroy the
   evidence of whatever caused it.

Only a copy that is `on_loan` can be returned.

**3. Close the loan.** `returned_at = now()`.

**4. Charge a fine, if one is owed.**

```php
$amount = $this->lateFine->handle($loan->due_at, $returnedAt, $copy->book);
if ($amount > 0) { Fine::create([...]); }
```

The whole calculation lives in
[`CalculateLateFine`](../../app/Actions/CalculateLateFine.php) — calendar days
late on the library clock, times the daily rate, capped at the book's
replacement cost. `ReturnBook` only records the answer. See
[business-rules.md § The late fine](../business-rules.md#the-late-fine) for the
rule itself.

An on-time return creates **no fine row at all**, rather than one for zero.
The database enforces one fine per loan with a unique index on `fines.loan_id`,
in addition to the lock.

**5. Hand the copy on.** `PromoteNextReservation` decides:

- **Somebody is waiting** → the longest-waiting member is promoted: status
  `ready`, `copy_id` set to this copy, `expires_at` 3 days out. The copy
  becomes **`on_hold`**, not available. It never touches the shelf.
- **Nobody is waiting** → the copy becomes `available` and goes back on the
  shelf.

Which reservation: the **lowest id** among the book's `waiting` reservations.
Ids are issued in the order reservations were made, so this is first come,
first served. It is claimed with an update that only matches while the row is
still `waiting`, so two copies of one book returned at the same instant cannot
both claim the same member — the loser moves to the next member in line.

> **`notified_at` is not written here.** Promotion sets `expires_at` (the hold
> clock starts now) but leaves `notified_at` null. It is claimed later, by the
> listener that actually sends the email, which is what makes a redelivered job
> unable to email the member twice. See
> [business-rules.md § Sent at most once per promotion](../business-rules.md#sent-at-most-once-per-promotion).

**6. Fire `BookReturned`,** after the promotion, so a listener that reads the
copy sees where it ended up.

### The order of events

```mermaid
flowchart TD
    A[Staff scans the loan] --> B[Transaction opens]
    B --> C[Lock the copy row FOR UPDATE]
    C --> D[Re-read the loan under its own lock]
    D --> E{Already returned?}
    E -->|yes| X1[LoanAlreadyReturned]
    E -->|no| F{Copy lost or damaged?}
    F -->|yes| X2[CopyCannotBeReturned]
    F -->|no| G{Copy available or on_hold<br/>while the loan is open?}
    G -->|yes| X3[CopyRecordInconsistent]
    G -->|no| H[Set returned_at = now]
    H --> I{Returned after due_at?}
    I -->|yes| J[CalculateLateFine<br/>days x rate, capped] --> K[Create one Fine row]
    I -->|no| L[No fine row at all]
    K --> M[PromoteNextReservation]
    L --> M
    M --> N{Any waiting reservation<br/>for this title?}
    N -->|yes| O[Claim the lowest id<br/>status = ready, copy_id = this copy<br/>expires_at = now + 3 days]
    O --> P[Copy status = on_hold]
    P --> Q[Fire ReservationReady]
    N -->|no| R[Copy status = available]
    Q --> S[Fire BookReturned]
    R --> S
    S --> T[Commit]
    T --> U[Events deliver: receipts and<br/>the ready-to-collect email are queued]
    X1 --> Y[Rollback, nothing written]
    X2 --> Y
    X3 --> Y
```

The two things to read off this diagram:

- **The fine is charged before the copy moves on.** They are in one
  transaction, so a promotion that fails takes the fine with it.
- **No email is queued until the commit.** Both events are
  `ShouldDispatchAfterCommit`, so a rolled-back return tells nobody anything.

## Every refusal

All extend `App\Exceptions\ReturnRefused`. The message is translated into the
language of the **staff member** at the desk, who is the one reading it. On the
desk form they appear as an error on the loan id field.

| Exception                                                                   | Fires when                                          |
| --------------------------------------------------------------------------- | --------------------------------------------------- |
| [`LoanAlreadyReturned`](../../app/Exceptions/LoanAlreadyReturned.php)       | The loan already has a `returned_at`                |
| [`CopyCannotBeReturned`](../../app/Exceptions/CopyCannotBeReturned.php)     | The copy is `lost` or `damaged`                     |
| [`CopyRecordInconsistent`](../../app/Exceptions/CopyRecordInconsistent.php) | An open loan whose copy is `available` or `on_hold` |

## What else it sets off

| Event                                              | Listener                  | Result                                                                                                                               |
| -------------------------------------------------- | ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| `ReservationReady` (from `PromoteNextReservation`) | `NotifyMemberOfReadyHold` | `ReservationReadyNotification` to the promoted member: title, barcode, the day to collect by                                         |
| `BookReturned`                                     | _(none yet)_              | Nothing. Fired anyway, so that something wanting to react to a return — a receipt, a report — need not change `ReturnBook` to do it. |

A return therefore emails **the next member**, not the one returning the book.

## The numbers it uses

| Number                                            | Value              | Source                                            |
| ------------------------------------------------- | ------------------ | ------------------------------------------------- |
| Fine per calendar day late                        | 10                 | `config/library.php` → `fine_per_day`             |
| Fallback cap, for a book with no price of its own | 500                | `config/library.php` → `default_replacement_cost` |
| How long a promoted copy is kept                  | 3 days             | `config/library.php` → `hold_days`                |
| The calendar days are counted on                  | Asia/Manila        | `config/library.php` → `timezone`                 |
| Price of replacing one book                       | per book, nullable | `books.replacement_cost`                          |

## Test coverage

**[`tests/Feature/ReturnBookTest.php`](../../tests/Feature/ReturnBookTest.php)** — 30 tests. The
fine rule is the bulk of it: on-time returns create no fine, a 5-day-late
return is exactly 50, calendar days are not 24-hour blocks, the **library**
timezone and not UTC decides the day, `app.timezone` has no effect at all, the
cap is the book's own price when set and the config default only when null.
Then the refusals, including a stale loan model being rejected because the loan
is re-read; the promotion rules (oldest waiting only, non-waiting and
other-book reservations never promoted, no reservations means available);
rollback when a later step fails; the unique index rejecting a second fine; and
that seeded demo fines equal what `ReturnBook` would charge for the same dates.

**[`tests/Feature/ReturnDeskTest.php`](../../tests/Feature/ReturnDeskTest.php)** (15) — the web
route, authorization, and how a refusal reaches the form.

**[`tests/Concurrency/ReturnLockContentionTest.php`](../../tests/Concurrency/ReturnLockContentionTest.php)** (3)
— two real processes. Proves that two simultaneous returns of one loan make the
second wait on the copy lock, that it is then refused, and that **only one fine
exists**; and that two copies of one book returned at once promote **two
different members**, not the same one twice.

Two mutation survivors in this path were real bugs and are now killed by named
tests: `$claimed > 0` in the promotion claim (mutating it makes every claim
look successful, skipping the next member), and `$alreadyTried = 0` (mutated to
`1` it skips reservation id 1 — invisible in the suite because ids never start
at 1 there, but fatal on a fresh database). See
[testing.md](../testing.md#survivors-that-were-real-and-the-tests-that-killed-them).

### What is not covered

- **A return racing an expiry or a cancellation.** All three take the copy lock
  and all three promote through the same action, so the argument is sound, but
  only return-versus-return and return-versus-reserve are actually raced across
  processes.
- **Recording a copy as lost or damaged.** No action exists; the refusals that
  read those statuses are tested against rows written directly.
- **Deadlock behaviour.** The lock order is argued, never tested.
- **Anything against Supabase's connection pooler.** The tests talk to
  PostgreSQL directly; a transaction-mode pooler can change how locks behave.
