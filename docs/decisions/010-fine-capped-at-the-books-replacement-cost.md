# 010 — A fine is capped at the book's own replacement cost

## Context

Late fines accrue at ₱10 a day and nothing stops them. A book thirty days
overdue would owe ₱300; a year overdue, ₱3,650. The library's actual loss from
a book that never comes back is the price of buying another one.

A cap was clearly needed. The question was what it should be measured against.

## Decision

**A fine never exceeds what it costs to replace the book.**

```php
min($daysLate * $finePerDay, $book->replacement_cost ?? config('library.default_replacement_cost'))
```

The book's own `books.replacement_cost` **always wins when it is set** —
whether it is higher or lower than the configured default. A book priced at
₱2,000 caps at ₱2,000; one priced at ₱120 caps at ₱120.

`config('library.default_replacement_cost')` (500) is a **fallback for books
with no price of their own**, explicitly _not_ a global cap.

One implementation, in
[`CalculateLateFine`](../../app/Actions/CalculateLateFine.php).

## Why

**The cap is a statement about the library's loss, not a leniency setting.**
Charging a member ₱600 for a book that costs ₱120 to replace is not a fine, it
is a penalty disconnected from any harm — and it is the kind of number a member
disputes successfully. Capping at the replacement cost makes the worst case
defensible in one sentence: _you can never owe more than the book is worth._

**A global cap gets the expensive books wrong.** If 500 were a hard ceiling,
a reference volume worth ₱3,000 that is never returned would cost the library
₱2,500 of real money, and the member who kept it would owe the same as someone
who kept a ₱120 paperback. The per-book price is the only figure that tracks
what actually happened.

**A global cap also gets the cheap books wrong**, in the other direction — a
₱120 book accruing to ₱500 is still charging four times the loss.

**Why a fallback at all:** most books have no price recorded, because there is
nowhere in the application to set one yet. Without a fallback the cap would be
null and fines would be unbounded for almost every book, which is the problem
this decision exists to solve.

## Reversed — global cap → per-book cap

**The original rule was a single configured maximum**, `default_replacement_cost`,
applied to every book.

**What forced the change:** asking what the number was _for_. A single cap
cannot be both "what this book costs" and "the most we will ever charge",
because those are different quantities that happen to coincide for an average
paperback. Once `books.replacement_cost` existed as a column, applying the
global cap _as well_ would have meant a book priced at ₱2,000 still capping at
₱500 — the library absorbing ₱1,500 because a config value said so.

**What it cost, and the lesson:** the first implementation of the per-book cap
had the comparison the wrong way round — it took the _lower_ of the two,
treating the config value as a ceiling over the book's price. **The test still
passed**, because the book in the fixture was priced below the default, so both
formulas gave the same answer. The bug was found by asking why the test did not
fail when the formula was changed.

That is the origin of the "assert the scenario is real before asserting the
outcome" lesson in
[testing.md](../testing.md#2-assert-the-scenario-is-real-before-asserting-the-outcome).
The test now covers a book priced **above** and a book priced **below** the
default, which is the only way to distinguish the two formulas.

## Consequences

**Good:**

- The worst case is always defensible, in both directions.
- One implementation. `ReturnBook` charges with it, the overdue notice quotes
  it, and the demo seeder plants fines with it — so an email, a till and a
  seeded fixture can never quote different numbers. A notice that worked the
  sum out for itself would have its own idea of the cap, and the first anyone
  would know is a member at the counter with a printed email.
- **The cap matters most in the overdue notice.** A book sixty days overdue has
  not accrued ₱600 if the book costs ₱120 — the notice says ₱120, because that
  is what the member will actually pay.

**Costs:**

- **There is nowhere to set `replacement_cost`.** The `/admin/books` pages were
  never built, so the column can only be populated by a seeder or in tinker,
  and in practice nearly every book falls back to 500. The per-book cap is
  therefore mostly theoretical in the running application. Recorded in
  [known-gaps.md](../known-gaps.md).
- **The column is nullable**, so every read needs the `??` fallback. A
  non-nullable column with a default would be simpler but would lose the
  distinction between "priced at 500" and "not priced".
- **Overdue notices never stop.** Once the cap is reached the fine stops
  growing, but the notice still repeats every three days quoting the same
  unchanging number forever. Recorded in
  [known-gaps.md](../known-gaps.md).

**What has to stay true:**

- **The book's own price always wins when set.** Not `min()` against the
  default — that was the bug.
- The rule stays in `CalculateLateFine` and nowhere else.
