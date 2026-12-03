# 008 — Calendar days on the library clock, not 24-hour blocks and not UTC

## Context

Three rules in this application depend on counting days:

- Whether a loan is **overdue**.
- How many days late a return is, and so **what the fine is**.
- Whether a **hold** has run out.

Timestamps are stored in UTC, which is correct for recording a moment. The
question is what "a day late" means when you have two UTC timestamps and a
member standing at the desk.

There were three candidate answers: subtract the timestamps and divide by 24
hours; compare the dates in UTC; or compare the dates on the library's own
calendar.

## Decision

**Calendar days, read on the library's clock** (`config/library.php` →
`timezone`, Asia/Manila).

> A loan is **overdue** when the copy is still out and the library's calendar
> has turned past the day it was due. It is **not** "the due timestamp has
> passed".

Both moments are converted to the library timezone, their _dates_ are read
there, and those dates are compared. One implementation,
`CalculateLateFine::daysLate()`, with `Loan::isOverdue()` and the `overdue`
SQL scope pinned to the same instant by `Loan::firstOverdueMomentUtc()`.

So a loan due at 9am Monday is **not** overdue at 3pm Monday. From Tuesday on
the library's calendar it is overdue, everywhere at once.

## Why

### Not 24-hour blocks

A member returning a book "a day late" has, in their understanding, kept it
into the next day. Measuring elapsed hours instead produces results nobody can
defend at a counter:

- A book due at 9am Monday, returned at 10am Tuesday, is 1 day late by both
  measures. Returned at 8am Tuesday it is **0 days late** by elapsed hours and
  1 by the calendar. The member who came in _earlier_ pays nothing and the one
  who came in an hour later pays ₱10, for the same calendar day.
- The amount owed would depend on the hour the book happened to be lent, which
  is an accident of when the member reached the desk.

The calendar rule is stateable in one sentence: _bring it back on the day it is
due and you owe nothing; every day after that is ₱10._

### Not UTC

Asia/Manila is UTC+8, so UTC's midnight falls at **8am Manila**. Counting days
in UTC means the library's day turns over mid-morning, and for the first eight
hours of every working day the application disagrees with the calendar on the
wall.

Concretely: a book due Monday and returned at 7am Tuesday in Manila is still
11pm Monday in UTC. In UTC it is not late. At the desk, the member is standing
there on Tuesday. The library has turned the page and the member knows it.

Same for holds. A hold stored as 16:30 UTC Thursday is Friday in Manila;
printing or judging the UTC date would tell that member to come a day early.

### The test that mattered

This rule is the reason for the "assert the scenario is real" lesson in
[testing.md](../testing.md#2-assert-the-scenario-is-real-before-asserting-the-outcome).
A timezone helper in a test dropped the offset, so a case written to be 7am
Tuesday in Manila was actually constructed as something else — and the test
passed against a rule that was wrong. The scenario has to be asserted before
the outcome.

## Reversed — UTC timestamps → the library calendar

**The original rule compared timestamps directly**: a loan was overdue when
`due_at < now()`, and days late were the elapsed difference.

**What forced the change:** working through what a member at the desk would
actually be told. Two cases broke it. A member returning at 3pm on the due date
was shown an "overdue" badge and refused a renewal — on a day the book could
still be returned with no fine at all. And a member returning at 7am Manila the
following day was charged nothing, because UTC still said the previous day.
Both are indefensible at a counter, and they are indefensible _in opposite
directions_, which is what showed the measure itself was wrong rather than its
threshold.

**What it cost:** every place that asked the question had to be found and
changed — the badge, the renewal refusal, the borrow refusal, the fine, the
`/my/loans` filter, the SQL scope. That sprawl is why there is now **one**
definition and
[`tests/Feature/OverdueDefinitionTest.php`](../../tests/Feature/OverdueDefinitionTest.php)
holding every caller to it.

**What was learned:** "is it late?" and "has the timestamp passed?" are
different questions, and only the first one is the business rule. The storage
format is not the calendar.

## Consequences

**Good:**

- One definition, one implementation, used by the badge, `can_renew`, the
  borrow refusal, the reservation refusal, the fine and the hold expiry. They
  cannot disagree.
- What a member may renew and what they would be fined for are the _same
  boundary_, by construction: a loan stops being renewable at exactly the
  moment returning it starts costing money.
- Every rule the library states counts days the same way, so the hold rule is
  not an exception ([013](013-holds-expire-whole-day-at-0030.md)).

**Costs:**

- **A whole-day grace period is baked in.** A book due at 9am Monday can be
  returned at 11:59pm Monday for free. That is intended, but it does mean the
  library never collects for part-days.
- **Every date shown to a member must be rendered on the library clock too**,
  or the display contradicts the rule. Email dates already are. **The UI is
  not done yet** — a due date of 7am Tuesday Manila is stored as 11pm Monday
  UTC and would read as Monday if rendered naively. Recorded in
  [known-gaps.md](../known-gaps.md).
- **No DST handling.** Asia/Manila does not observe it, so the conversion is
  never exercised across a transition. Recorded in
  [known-gaps.md](../known-gaps.md).

**What has to stay true:**

- **Nothing compares `due_at` to a time itself.** Every caller asks
  `Loan::isOverdue()`, the `overdue` scope, or `CalculateLateFine::daysLate()`.
- `app.timezone` stays UTC and plays no part in any rule —
  [009](009-library-timezone-separate-from-app-timezone.md).
