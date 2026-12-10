# 013 — Holds expire whole-day, at 00:30; expired holders drop out rather than re-queue

## Context

When a copy is set aside for a member, `expires_at` is written as "now plus
`hold_days`" — a timestamp, because "now" is a moment. The member is told a
copy is waiting for them.

Two questions follow, and they are independent: **when exactly does the hold
run out**, and **what happens to the member who lost it**.

## Decision

Three parts.

1. **A hold lasts whole calendar days**, on the library clock. The timestamp is
   read as _naming a day_; the hold is good for the whole of that day and
   lapses when the next library day begins.
2. **The expiry command runs at 00:30** on the library clock, daily.
3. **An expired holder is not re-queued.** The reservation becomes `expired`
   and that is the end of it — they keep their place in no queue.

## Why

### Whole days, not 72 hours

**Consistency first.** Every other rule the library states to a member counts
calendar days on the library clock — overdue, fines, due-soon reminders
([008](008-calendar-days-on-the-library-clock.md)). A hold counting 72 actual
hours would be the single exception, and exceptions in a rule set are how
members lose trust in all of it.

**And it is indefensible at the desk.** A hold granted at 2:30pm Monday would
lapse at 2:30pm Thursday. A member arriving at 4pm on Thursday — on the third
day, during opening hours, holding the email that says three days — is told it
has run out. There is no version of that conversation a librarian wins.

Reading the timestamp as a day means the member always gets **at least** the
full `hold_days` and never loses the copy part-way through one.

### 00:30

The time follows from the rule rather than being a preference:

- **Nothing can expire before midnight.** A hold lasts whole days, so the
  earliest any hold can have run out is the instant a new library day begins.
  Running earlier does no work.
- **Every minute later is waste.** A copy sitting behind the counter is a copy
  somebody queued for is not reading.
- **It is the only hour at which no member can be surprised.** A member whose
  hold ends today keeps the copy through all of today and can collect at any
  hour. The hold is only ever taken away overnight, when the library is shut
  and nobody is on their way in. An afternoon run would take a book from
  someone part-way through the last day they were promised — the exact failure
  the whole-day rule exists to prevent, reintroduced by the scheduler.

The half hour of slack puts the run unambiguously inside the new library day
even if the server's clock is slightly out, rather than landing on the
boundary.

### Not re-queueing the expired holder

The alternative — quietly putting them at the back of the queue — was
considered and rejected on three grounds:

- **It never terminates.** A member who has stopped wanting the book keeps a
  place in a queue of people who do, and nothing removes them. They lapse,
  re-queue, are promoted, lapse again, and hold up the front of the queue for
  one hold period _every time around_. Members who actually want the book wait
  behind someone who does not.
- **It takes a decision that is the member's.** Re-queueing assumes they still
  want it. Nobody asked them, and the evidence available — they did not come in
  for three days — points the other way.
- **The honest version is simpler to state.** _If you do not collect it within
  three days, the copy goes to the next person and you keep your place in no
  queue._ A member who still wants the book reserves it again in one click,
  and then they are in the queue **because they chose to be**, with a position
  they can see on `/my/reservations`.

**Nothing about this is a punishment.** An expired reservation blocks nothing:
it does not count against `max_reservations` (only `waiting` and `ready` do),
and the member may reserve the same book again immediately.

## Consequences

**Good:**

- The hold rule reads the same way as every other day-counting rule.
- Members never lose a copy during opening hours.
- The queue stays made of people who want the book, and cannot be blocked
  indefinitely by someone who does not.
- An uncollected hold and a cancelled one are **indistinguishable from the
  queue's point of view**, which is the intent — the next member should not
  have to care _why_ the copy came free. Both release through
  `PromoteNextReservation`.

**Costs:**

- **A hold is effectively longer than three days.** Granted at 2:30pm Monday,
  it survives all of Thursday and dies at midnight — closer to 3.4 days. The
  copy is out of circulation for that extra part-day.
- **This rule leans entirely on the member having been told.** `expires_at`
  starts running at promotion, so a member who never receives the email loses
  the copy _and_ their place with no warning. That is why the notification has
  the claim-and-release machinery it does
  ([016](016-claim-then-send-with-release-on-failure.md)) — and why the
  remaining kill-the-worker window matters more here than anywhere else.
- **The expiry is the only flow with no human actor**, so it had to be written
  for a scheduler nobody watches: each reservation in its own transaction, one
  failure not stopping the rest, safe to run twice, counts logged. See
  [process/expire-hold.md](../process/expire-hold.md).
- **`HoldNotExpirable` refuses loudly rather than no-op-ing**, because "already
  done" and "just done" must not look alike to a program — the one confusion
  that could release a copy twice.

**What has to stay true:**

- **The command stays idempotent.** Every reservation is re-read under its lock
  and refused if no longer `ready` or not actually lapsed.
- The 00:30 schedule entry keeps `timezone(config('library.timezone'))`.
  Without it the run lands at 08:00 Manila — mid-morning, taking books from
  members who are on their way in.

> **Flagged:** nothing tests the schedule _registration_ — change 00:30 to
> 00:30 UTC and every test still passes. See
> [known-gaps.md](../known-gaps.md#the-schedule-registration-is-untested).
