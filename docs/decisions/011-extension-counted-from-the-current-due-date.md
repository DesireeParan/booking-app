# 011 — A renewal extends from the current due date, not from today

## Context

A renewal adds `renewal_days` (7) to a loan. There are two defensible places to
add them from: the day the member asks, or the loan's existing due date.

A loan due on the 20th, renewed on the 10th, becomes due on the **17th** under
the first rule and the **27th** under the second.

## Decision

**The extension is added to the loan's current due date.**

```php
'due_at' => $lockedLoan->due_at->copy()->addDays(7)
```

## Why

**Renewing never costs you days.** That is the whole argument, and it is the
sentence a librarian can say at the desk.

Counted from today, a member who renews three days early ends up with a due
date **three days sooner** than the extension they were promised. They asked
for seven more days and got four. The rational response is to never renew
early — to wait until the final day, every time — which means the rule actively
teaches members to leave things late. A rule whose optimal play is
procrastination is a badly designed rule.

Counted from the due date, every member gets exactly one extra `renewal_days`
whenever they ask. Renewing on the first day and renewing on the last day give
the same outcome, so there is nothing to game and no reason to delay.

**It also makes the maximum predictable.** With a 14-day loan period and one
7-day renewal, a copy is never out more than **21 days** from the day it was
lent, full stop. Counted from today, the maximum would depend on when the
member happened to click, and a copy could be out for 21 days or 15 with no
pattern anyone could state.

**The obvious objection does not apply here.** Counting from the due date
could, in principle, hand out a due date that has already passed — renew a loan
three weeks overdue and the "extension" lands in the past. That cannot happen,
because **an overdue loan cannot be renewed at all**
([process/renew.md](../process/renew.md), rule 3). The current due date is
therefore never in the past when this line runs. The two rules depend on each
other, which is worth knowing before relaxing either.

## Consequences

**Good:**

- The rule is one sentence and members never feel punished for being organised.
- The maximum loan length is a fixed, stateable number: 21 days.
- No incentive to wait, so renewals arrive spread out rather than bunched on
  due dates.

**Costs:**

- **A member who renews very early holds the book longer in total** than one
  who renews on the last day — 7 days from a due date they had not reached
  yet. That is the intended trade: predictability for the member over
  optimality for the library.
- **It depends on the overdue rule.** If the "cannot renew an overdue loan"
  refusal were ever removed, this line would start producing due dates in the
  past and would need `max(now(), $due_at)` or similar. The dependency is not
  enforced by anything but the order of the checks.
- **A renewal does not re-arm the due-soon reminder.**
  `loans.due_reminder_sent_at` is set once and never cleared, so a member who
  renews on the strength of a reminder and then forgets again hears nothing
  until the book is overdue. That is a separate judgement call — recorded in
  [known-gaps.md](../known-gaps.md) and pinned by the test
  _a renewal does not re-arm the due-soon reminder_.

**What has to stay true:**

- **The overdue refusal must stay ahead of this line.** It is what guarantees
  the current due date is in the future.
- `max_renewals` is 1, so this compounds at most once. If it were raised,
  "never out more than 21 days" becomes "never out more than 14 + 7 × n", which
  is still predictable but worth restating.
