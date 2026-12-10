# Renewing a loan

## What it is

A member gets more time with a copy they already have: 7 more days, once. The
copy never moves and nothing physical happens — only `due_at` changes.

The rule that gives this flow its character is **somebody else's queue beats
your convenience**. A renewal is refused the moment another member is waiting
for the book, which is also what makes this the flow most entangled with
reserving: the two have to be ordered against each other, and that ordering is
the subtlest piece of locking in the application.

## Trigger

Three entry points, all calling
[`App\Actions\RenewLoan`](../../app/Actions/RenewLoan.php) and adding no rule
of their own:

| Entry point                 | Route / operation                                    | Authorized by                                        |
| --------------------------- | ---------------------------------------------------- | ---------------------------------------------------- |
| The member's own loans page | `POST /my/loans/{loan}/renew` (`my.loans.renew`)     | `LoanPolicy::renew` — the borrower, nobody else      |
| The librarian desk          | `POST /desk/loans/{loan}/renew` (`desk.loans.renew`) | `LoanPolicy::renewForMember` — staff, for any member |
| GraphQL                     | `renewLoan(loanId: ID!)`                             | `@guard` + `@canFind(ability: "renew")`              |

A librarian posting to the member route, or a member posting to the desk
route, gets 403. `renewLoan` in GraphQL is the **member's own** mutation: a
librarian is refused there too, and there is no staff renewal mutation at all —
the desk route is the only way. A loan that does not exist and a loan belonging
to someone else produce the _same_ unauthorized error, so ids cannot be probed.

## The walkthrough

One transaction throughout.

**1. Lock the copy, then re-read the loan.**

```php
$copy       = BookCopy::query()->whereKey($loan->book_copy_id)->lockForUpdate()->firstOrFail();
$lockedLoan = Loan::query()->whereKey($loan->getKey())->lockForUpdate()->firstOrFail();
$lockedLoan->setRelation('bookCopy', $copy);
```

**The copy lock is the one that matters, and locking the loan alone would be a
silent bug.** A reservation joining the queue does not touch the loan row at
all. If a renewal locked only its loan, a reservation arriving a moment earlier
would not be waited for and would not be seen — **both would succeed**, and a
member would have renewed a book somebody had just queued for.

`ReserveBook` closes that by locking **every copy of the book** before it
checks anything. The two actions therefore contend on the same rows and one
waits for the other. Whichever order they arrive in, the result is consistent:

- Reservation commits first → the renewal waits, sees the queue, is refused.
- Renewal commits first → the reservation still goes ahead (a renewal does not
  close a queue, it only means the copy comes back later), and the loan cannot
  be renewed again past the queue.

**2. Ask `refusalFor()` for the reason this cannot happen.** The rules are
checked in this order, cheapest first; the first that fails wins.

1. The loan already has a `returned_at` → `RenewalLoanReturned`.
2. It has been renewed `max_renewals` (1) times → `RenewalLimitReached`.
3. It is overdue → `RenewalLoanOverdue`. By
   [the one definition](../business-rules.md#what-overdue-means): a loan due at
   9am Monday can still be renewed at 3pm Monday — the same moment it could be
   returned without a fine — and is refused from Tuesday, when returning it
   would cost a day's fine.
4. Somebody else is waiting → `RenewalBookIsWanted`. Either another member has
   a `waiting` reservation on the book, or a `ready` reservation naming **this
   copy**. The borrower's own reservations never count. A `ready` reservation
   naming a _different_ copy does not count either: that member already has a
   copy set aside, and renewing this one takes nothing from them.
5. The borrower has an unpaid fine, on any loan →
   `RenewalMemberHasUnpaidFine`. A paid fine does not block.

**3. Extend the loan.**

```php
$lockedLoan->update([
    'due_at'   => $lockedLoan->due_at->copy()->addDays(7),   // from the CURRENT due date
    'renewals' => $lockedLoan->renewals + 1,
]);
```

Nothing else changes. The copy stays `on_loan`.

### The 7 days are counted from the current due date

A loan due on the 20th and renewed on the 10th is then due on the **27th**, not
the 17th.

The defensible version at the desk is: _renewing never costs you days_. Counted
from today, a member who renews three days early ends up three days worse off
than the extension they were promised, so the only sensible play would be to
wait until the last day. Counted from the due date, every member gets exactly
one extra `renewal_days` whenever they ask, and nobody is punished for being
organised. It also makes the maximum predictable: 14 days plus one 7-day
renewal means a copy is never out more than 21 days.

An overdue loan cannot be renewed, so the current due date is never in the
past, and counting from it can never hand out a due date that has already gone.

## Every refusal

All extend `App\Exceptions\RenewalRefused`. The message is translated for the
**person who asked** — the member on their own page, the librarian at the desk
— because they are the one reading it, and is worded so it reads correctly for
either. A refusal appears as an error on `loan` on the member's page and on
`loan_id` at the desk.

| Exception                                                                           | Fires when                                                |
| ----------------------------------------------------------------------------------- | --------------------------------------------------------- |
| [`RenewalLoanReturned`](../../app/Exceptions/RenewalLoanReturned.php)               | The loan is already back                                  |
| [`RenewalLimitReached`](../../app/Exceptions/RenewalLimitReached.php)               | `renewals >= max_renewals`                                |
| [`RenewalLoanOverdue`](../../app/Exceptions/RenewalLoanOverdue.php)                 | The loan is overdue                                       |
| [`RenewalBookIsWanted`](../../app/Exceptions/RenewalBookIsWanted.php)               | Another member is waiting for the book or holds this copy |
| [`RenewalMemberHasUnpaidFine`](../../app/Exceptions/RenewalMemberHasUnpaidFine.php) | The borrower owes money on any loan                       |

## Staff bypass nothing

A librarian may renew **on a member's behalf**, and that is all the ability
does: it decides who may ask. Staff are exempt from **none** of the five rules.
`RenewLoan::handle()` takes only the loan and the person asking — there is no
override flag to pass, so there is nothing to pass accidentally.

The reasoning: nothing in the schema records who overrode a rule or why, so an
unrecorded exception would be a loophole nobody could audit. The things staff
might want to override are better fixed at their cause — take payment of the
fine, get the overdue book back. If an override is ever needed it has to arrive
with its own policy ability and its own record of who used it and why.

## What else it sets off

**Nothing.** No event, no notification, no promotion. A renewal is the only
flow here that changes state and tells nobody — the member did it themselves
and can see the new date on the page.

It does have one quiet consequence: a renewal **does not re-arm the due-soon
reminder**. `loans.due_reminder_sent_at` is set once and never cleared, so a
member who renews is not reminded again about the new date. That is a judgement
call, not an oversight, and the test `a renewal does not re-arm the due-soon
reminder` exists so changing it is a decision rather than an accident.

## `can_renew` asks this action, not a copy of it

[`LoanResource`](../../app/Http/Resources/LoanResource.php) holds no renewal
limit and no renewal logic. It calls `RenewLoan::refusalFor()` — the same
method `handle()` runs under its locks — and shows `can_renew` (true when it
returns nothing) and `renewal_refusal` (the reason, translated for whoever is
looking).

The flag is **advisory**. It is computed without locks, so it can be true when
the member clicks and false a moment later; `handle()` is what decides. A test
replaces one rule inside `RenewLoan` and checks the loans page changes with it,
so the button and the rule cannot drift apart.

It costs up to **two extra queries per loan** on the page — see
[known-gaps.md](../known-gaps.md).

## The numbers it uses

| Number                              | Value       | Source                                |
| ----------------------------------- | ----------- | ------------------------------------- |
| Times one loan may be renewed       | 1           | `config/library.php` → `max_renewals` |
| Days a renewal adds                 | 7           | `config/library.php` → `renewal_days` |
| The calendar "overdue" is judged on | Asia/Manila | `config/library.php` → `timezone`     |

## Test coverage

**[`tests/Feature/RenewLoanTest.php`](../../tests/Feature/RenewLoanTest.php)** — 34 tests: each
refusal; the extension counted from the due date rather than from today; the
"someone is waiting" rule in all its shapes (a waiting reservation blocks, a
ready one naming this copy blocks, one naming a different copy does not, the
borrower's own never does); staff getting the same refusals as members; both
routes' authorization; and the `can_renew` flag following the action.

**[`tests/Feature/MyLoansTest.php`](../../tests/Feature/MyLoansTest.php)** (9) — the page,
including the test that swaps a rule inside `RenewLoan` and watches `can_renew`
change with it.

**[`tests/Feature/LoanPolicyTest.php`](../../tests/Feature/LoanPolicyTest.php)** (5) — `renew`
versus `renewForMember`.

**[`tests/Concurrency/RenewLockContentionTest.php`](../../tests/Concurrency/RenewLockContentionTest.php)** (6)
— the most interesting tests in the suite. Two real connections prove a renewal
blocks on the copy lock and then decides on what committed, against a second
renewal, a return, and **a reservation** — with both sides running as real
application code (`ReserveBook` in the test's open transaction, `RenewLoan` in
a separate process). A second test runs the pair in the opposite order and
checks exactly one succeeds either way round.

It also keeps a deliberate **control**: a reservation written by hand _without_
the copy lock, which lets both succeed. That is the outcome the lock exists to
prevent, and it is why removing the lock from `ReserveBook` would be a silent
correctness regression rather than a performance tweak.

### What is not covered

- **Deadlocks.** The lock ordering is argued in docblocks, never tested. One
  mutation survivor here is `lockHeldCopy`'s null guard, which survives even
  the Concurrency suite because it is a lock-_ordering_ step rather than a
  correctness one — unobservable in outcome, and the thing to revisit if
  deadlocks ever appear in production.
- **Any interleaving but the ones staged.** One deterministic order per test.
- **The `can_renew` query cost under load.** Correct, but never measured.
