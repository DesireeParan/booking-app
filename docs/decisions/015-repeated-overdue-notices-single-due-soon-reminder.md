# 015 — Overdue notices repeat every 3 days; the due-soon reminder is sent once

## Context

Two scheduled messages reach members about loans:

- **Due-soon**, the day before a loan falls due.
- **Overdue**, once a loan is late.

Each needed a frequency, and the obvious instinct is to treat them the same way
— both once, or both repeating. They are treated differently on purpose.

## Decision

| Message                     | Frequency                              | Claim column                   | Released on failure? |
| --------------------------- | -------------------------------------- | ------------------------------ | -------------------- |
| `LoanDueSoonNotification`   | **Once per loan, ever**                | `loans.due_reminder_sent_at`   | **No**, deliberately |
| `OverdueNoticeNotification` | **Every 3 days** while the book is out | `loans.overdue_notice_sent_at` | **Yes**              |

`reminder_days_before` is **1**. `overdue_notice_interval_days` is **3**.

## Why

### The difference is the fine

Before the due date, **nothing is at stake**. The book is not late, no money is
accruing, and the member has a whole day to act. One message is a courtesy; a
second would be nagging.

After the due date, **money is accruing at ₱10 a day**, and an overdue loan
also silently blocks the member from borrowing or reserving anything else. A
single notice that is missed — filed, filtered, sent to an address they no
longer read — costs that member real money for weeks, and the first they hear
of it is a number at the desk. A member who never saw the notice experiences
the library as simply broken.

**So silence costs nothing before the due date and costs money after it.** That
asymmetry is the whole decision.

### Why one day, not a week

The reminder exists to be **acted on**, and the only two things a member can do
about it — bring the book back, or renew it — both need a day in hand, not
seven. Told a week ahead they file it and forget it. Told on the morning it is
due, the message arrives at the same time as the deadline and saves nobody a
fine.

The window is a **whole library day**, not a moment (`Loan::scopeDueSoon()`). A
loan due at 9am tomorrow and one due at 11pm tomorrow are both due tomorrow; a
reminder catching only one would be a rule that quietly depended on the hour a
book happened to be lent.

Overdue loans are excluded, and that falls out of the dates rather than needing
a filter — an overdue loan is due strictly _before_ the start of today, and a
due-soon loan is due at or after the start of tomorrow, so the two can never be
the same loan.

### Why three days, not daily

The case against repeating is real: nobody wants to be nagged, and a library
that emails every morning teaches its members to filter it.

Three days is the interval that can be defended to a member: **often enough
that the fine cannot run away unseen** (three days is ₱30, not ₱300), **rare
enough that it is a reminder rather than a dunning campaign**. A member who
comes back on the first notice hears from us exactly once.

### Why the due-soon claim is _not_ released on failure

This is the one place the three messages differ, and it looks like an
oversight. It is not.

- **Nothing runs down against a member who misses a due-soon reminder.** No
  clock, no queue place, no money. Compare the ready-to-collect message, where
  silence costs them the copy and their place in the queue
  ([016](016-claim-then-send-with-release-on-failure.md)), and the overdue
  notice, where silence costs them ₱10 a day.
- **Releasing would achieve almost nothing mechanically.** The command runs
  once a day and selects loans due _tomorrow_. By the next run this loan is due
  **today** and no longer matches, so a released claim would never be picked
  up. Making a retry meaningful would mean widening the window to include loans
  due today — which is precisely the message `reminder_days_before` exists to
  avoid sending.

A reminder that fails for good is one that member does not get. It sits in
`failed_jobs` where an operator can see it and retry by hand.

### What the messages say, and what they do not

**`LoanDueSoonNotification` deliberately says nothing about fines.** Nothing is
owed yet, and leading with a threat turns a courtesy into a demand.

**`OverdueNoticeNotification` says the fine so far _and_ the daily rate**,
because a running total read as a final bill surprises the member twice. The
amount comes from `CalculateLateFine` — the same action that charges at the
desk — so an email and a till can never quote different numbers
([010](010-fine-capped-at-the-books-replacement-cost.md)).

## Consequences

**Good:**

- Each message's frequency matches what silence costs.
- A member returning promptly hears from the library once, or not at all.
- Both claims are conditional single-statement `UPDATE`s, so the database
  arbitrates and two workers racing cannot both send.

**Costs:**

- **A failed due-soon reminder is silently never sent.** Recorded in
  [known-gaps.md](../known-gaps.md).
- **A renewal does not re-arm the reminder**, so a member who renews and then
  forgets again hears nothing until overdue
  ([011](011-extension-counted-from-the-current-due-date.md)).
- **Overdue notices never stop and never escalate.** A book never returned is
  notified every three days indefinitely, even after the fine hits the
  replacement-cost cap and stops growing — repeating the same number forever. A
  real library escalates; this one has no machinery for it.
- **The fine is recalculated per notification**, which is cheap for one loan
  and a thousand calls for a thousand overdue loans.

**What has to stay true:**

- The claim is taken **before** sending, in one statement, never
  read-then-write.
- `scopeDueSoon` and `scopeOverdue` must stay mutually exclusive by their
  dates, not by a filter — the test _a loan already overdue gets no due-soon
  reminder_ pins it.
