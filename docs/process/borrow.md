# Borrowing a book

## What it is

A librarian hands one physical copy to one member and the library records that
it is out. The member keeps it for 14 days. This is the only way a copy leaves
the building legitimately, and it is the flow every other one is defined
against: a return undoes it, a renewal extends it, a reservation queues for it.

Nothing here is self-service. A member cannot borrow for themselves — someone
at the desk does it for them.

## Trigger

Started by **staff only**: a librarian or an administrator
(`User::isStaff()`). Two entry points, both calling
[`App\Actions\BorrowBook`](../../app/Actions/BorrowBook.php) and adding no rule
of their own:

| Entry point        | Route / operation                        | Authorized by                                                    |
| ------------------ | ---------------------------------------- | ---------------------------------------------------------------- |
| The check-out desk | `POST /desk/loans` (`desk.loans.store`)  | `role:librarian,admin` middleware **and** `LoanPolicy::checkOut` |
| GraphQL            | `borrowBook(copyId: ID!, memberId: ID!)` | `@guard` + `@canModel(ability: "checkOut")`                      |

Both take the copy and the member as arguments, because the staff member
operating the desk is not the person borrowing.

## The walkthrough

Everything below happens inside **one transaction**. If any write fails, none
of it is kept.

**1. Lock the copy.**

```php
$lockedCopy = BookCopy::query()->whereKey($copy->getKey())->lockForUpdate()->firstOrFail();
```

The copy row is re-read with `FOR UPDATE`, not trusted from the caller. A model
loaded even a second ago may describe a copy that has since been lent, lost or
put on hold. Everything after this point reads the locked row.

**2. Lock the member.**

```php
User::query()->whereKey($member->getKey())->lockForUpdate()->value('id');
```

The copy lock stops two people taking the _same_ copy. It does nothing about
one member being handed _two different_ copies at the same instant, each
transaction seeing two active loans and each concluding there is room for a
third. Locking the member closes that gap.

**The order — copy, then member — is fixed and matters.** `ReserveBook` takes
the same two locks in the same order. Two transactions that take the same rows
in the same order can never hold one each and wait on each other, so this pair
cannot deadlock.

**3. Check the rules, in this order.** The first failure refuses and nothing is
written.

1. **Is the copy lendable?** `available`, or `on_hold` _with a ready
   reservation naming it_. Anything else refuses. An `on_hold` copy nobody is
   waiting for is not lendable — that state would be corrupt data, not an
   opportunity.
2. **Fewer than 3 active loans?** A loan is active while `returned_at` is null.
3. **No overdue loan?** By [the one definition](../business-rules.md#what-overdue-means),
   via `Loan::scopeOverdue()`.
4. **No unpaid fine?** Any fine with `paid_at` null, on any loan. A paid fine
   does not block.
5. **Is this copy being kept for somebody else?** A `ready` reservation naming
   this `copy_id` for any member other than this one.

Check 5 comes last deliberately: it is the only one that needs the member's
identity _and_ the copy's hold state together, and by then both are known.

**4. Write the loan.**

```php
$loan = Loan::create([
    'borrowed_at' => now(),
    'due_at'      => now()->addDays(14),   // library.loan_period_days
    'renewals'    => 0,
]);
$lockedCopy->update(['status' => CopyStatus::OnLoan]);
```

**5. Close out the member's reservations for this title.** Their `waiting`
reservations for the book, and their `ready` reservation for _this_ copy,
become `fulfilled` — they have the book, so there is nothing left to queue for.

A `ready` reservation of theirs naming a **different** copy is deliberately
left alone: that other copy is still being kept at the desk for them, and
closing it would shelve a copy nobody told them they had lost.

**6. Fire `BookBorrowed`,** inside the transaction but delivered after it
commits (`ShouldDispatchAfterCommit`). A borrow that rolls back sends no
receipt for a loan nobody has.

## Every refusal

All extend `App\Exceptions\BorrowingRefused`. The message is translated into
the **member's** saved language, not the language of the librarian making the
request — a Filipino member gets a Filipino reason even though an English-
speaking librarian typed the barcode. Strings are in `lang/en.json` and
`lang/fil.json`.

| Exception                                                               | Fires when                                                                                 | Shown on field |
| ----------------------------------------------------------------------- | ------------------------------------------------------------------------------------------ | -------------- |
| [`CopyNotAvailable`](../../app/Exceptions/CopyNotAvailable.php)         | The copy is `on_loan`, `lost`, `damaged`, or `on_hold` with no ready reservation naming it | `barcode`      |
| [`CopyOnHoldForAnother`](../../app/Exceptions/CopyOnHoldForAnother.php) | A ready reservation names this copy for a different member                                 | `barcode`      |
| [`BorrowLimitReached`](../../app/Exceptions/BorrowLimitReached.php)     | The member already has `max_active_loans` out                                              | `member_id`    |
| [`MemberHasOverdueLoan`](../../app/Exceptions/MemberHasOverdueLoan.php) | Any loan of theirs is overdue                                                              | `member_id`    |
| [`MemberHasUnpaidFine`](../../app/Exceptions/MemberHasUnpaidFine.php)   | Any fine of theirs is unpaid                                                               | `member_id`    |

## What else it sets off

| Event          | Listener          | Result                                                              |
| -------------- | ----------------- | ------------------------------------------------------------------- |
| `BookBorrowed` | `SendLoanReceipt` | `LoanReceiptNotification` to the borrower: title, barcode, due date |

Queued, so the desk never waits on a mail server. Sent in the member's own
language. Nothing else reacts to a borrow.

## The numbers it uses

| Number                 | Value   | Source                                    |
| ---------------------- | ------- | ----------------------------------------- |
| Most books out at once | 3       | `config/library.php` → `max_active_loans` |
| Loan period            | 14 days | `config/library.php` → `loan_period_days` |

## Test coverage

**[`tests/Feature/BorrowBookTest.php`](../../tests/Feature/BorrowBookTest.php)** — 23 tests covering
the happy path and the due date; every refusal; the boundary cases that matter
(2 active loans plus 3 returned ones still borrows; a loan returned late does
not count as overdue; a paid fine does not block; another member's fine does
not block); the whole hold model (two holds on one book each belong to their
own copy, a hold on another copy does not block this one, an ended hold holds
nothing); which reservations a borrow fulfils and which it leaves alone;
rollback when a later write fails; and that refusals speak the member's
language.

**[`tests/Feature/CheckOutDeskTest.php`](../../tests/Feature/CheckOutDeskTest.php)** (8) and
**[`CheckOutAuthorizationTest.php`](../../tests/Feature/CheckOutAuthorizationTest.php)** (9) —
the web route and who may reach it.

**[`tests/Feature/BorrowConcurrencyTest.php`](../../tests/Feature/BorrowConcurrencyTest.php)** (2)
— races staged inside one process.

**[`tests/Concurrency/BorrowLockContentionTest.php`](../../tests/Concurrency/BorrowLockContentionTest.php)** (3)
— two real connections, two real processes. Proves the copy lock and the member
lock each make a second transaction _wait_, observed blocked in
`pg_stat_activity`, and that the waiter then decides on what the first
committed. Delete the copy lock and the first test fails; delete the member
lock and the second does.

### What is not covered

- **Borrowing racing an expiry.** `ExpireHold` takes the same copy lock, so the
  ordering should hold, but no contention test drives the two against each
  other. The argument is in the code; the proof is not.
- **Any interleaving but the one staged.** The concurrency tests check one
  deterministic order of events each. They are not load tests and say nothing
  about deadlocks — the copy-then-member lock order is argued in `BorrowBook`'s
  docblock, not tested.
- **Recording a copy as lost or damaged.** There is no action for it. Those
  statuses can only be set by a seeder or by hand, so the refusals that read
  them are tested against rows written directly.
