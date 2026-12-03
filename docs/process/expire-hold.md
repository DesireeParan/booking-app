# Expiring an uncollected hold

## What it is

A member was told a copy was waiting for them and never came in. This is what
takes it back.

Without it, a `ready` reservation is a copy held forever: the member who
stopped caring keeps it, and everybody queued behind them waits on a book
sitting on a shelf behind the counter. Expiry is the only thing that ends that,
and it is the only flow in the system driven by **nobody** — no member, no
librarian, just the clock.

That changes how it is written. Every caller is a program, so it refuses
loudly rather than doing nothing quietly, and it is built to be run by a
scheduler nobody is watching.

## Trigger

The scheduled command `library:expire-holds`, **daily at 00:30 on the library
clock** (`routes/console.php`). It has no web route and no GraphQL mutation;
nothing user-facing can start it.

```
Scheduler (00:30 Asia/Manila)
  └─ App\Console\Commands\ExpireHolds          finds what has lapsed
       └─ App\Actions\ExpireHold::lapsedBy()   the query
       └─ App\Actions\ExpireHold::handle()     once per reservation
            └─ App\Actions\PromoteNextReservation
```

The command holds **no rule of its own**: which reservations are due is
`ExpireHold::lapsedBy()`, and the check each row then has to pass is
`ExpireHold::hasLapsed()`. Both live in the same class, so the query that
selects a row can never select one the action would then refuse.

### Why 00:30

The time follows from the rule rather than being a preference:

- A hold lasts whole calendar days, so the earliest any hold can have run out
  is the instant a new library day begins. There is nothing to expire before
  midnight.
- Every minute after that is a minute a copy sits behind the counter that
  somebody else could be reading.
- **It is the only hour at which no member can be surprised.** A member whose
  hold ends today keeps the copy through the whole of today and can collect it
  at any hour; the hold is only ever taken away overnight, when the library is
  shut and nobody is on their way in. An afternoon run would take a book from
  somebody part-way through the last day they were promised.

The half hour of slack past midnight puts the run unambiguously inside the new
library day even if the server's clock is slightly out, rather than landing on
the boundary itself.

## A hold lasts whole days, not 72 hours

`expires_at` is a timestamp, because a promotion writes "now plus `hold_days`"
and "now" is a moment. But it is **read as naming a day**. The hold is good for
the whole of the day that timestamp falls on, on the library's clock, and
lapses when the next library day begins.

```php
private function hasLapsed(Reservation $reservation, CarbonInterface $at): bool
{
    return $reservation->expires_at->lessThan($this->startOfLibraryDay($at));
}
```

This is the same measure as [overdue](../business-rules.md#what-overdue-means)
and the same as a late fine, deliberately. Every other rule the library states
to a member counts calendar days, so a hold counting 72 actual hours would be
the single exception — and it would be indefensible at the desk: a hold granted
at 2:30pm Monday would lapse at 2:30pm Thursday, and a member arriving at 4pm
on Thursday would be told their three-day hold had run out _on its third day,
during opening hours, while they stood there_.

Reading the timestamp as a day means the member always gets at least the full
`hold_days` and never loses the copy part-way through one.

`startOfLibraryDay()` does the conversion: take the moment, move it to the
library timezone to find out which day it is _there_, take midnight of that day
in that timezone, hand the result back in UTC. With Asia/Manila that is 16:00
UTC the previous day.

## The walkthrough

### The command, over the batch

**1. Read the lapsed ids once, up front.**

```php
$lapsed = $expireHold->lapsedBy(now())->pluck('id');
```

Once, not re-queried in the loop — because expiring a hold _promotes the next
member_, which writes a fresh `ready` row with a new `expires_at`. A query
re-run mid-loop would be reading a queue this command is itself changing.

**2. Loop, one reservation at a time**, counting `expired`, `promoted`,
`skipped` and `failed`.

Three properties are deliberate:

- **Each reservation is its own transaction.** `ExpireHold` opens one per call;
  the loop opens none. A hundred lapsed holds are a hundred short transactions
  rather than one long one, so row locks are held briefly and the desk is never
  blocked behind the nightly run. A failure part-way through keeps every expiry
  already committed.
- **One failure does not stop the rest.** Each call is wrapped; a raising
  reservation is logged, counted as failed, and the loop moves on. A single bad
  row must not leave ninety-nine other members stuck behind holds nobody is
  collecting — which is the very problem this command exists to fix.
- **Running it twice is safe.** Each reservation is re-read under its lock
  inside `ExpireHold`, which refuses anything no longer `ready` or not actually
  lapsed. A second run finds the first run's work and skips it, so no copy is
  ever released twice.

**3. Report.** A log line and a one-line summary
(`Expired 3 hold(s): 2 passed to the next member, 1 skipped, 0 failed.`).
**Skips are counted separately from failures**, so a clean repeat run reads as
clean rather than alarming. The command exits non-zero only when something
genuinely failed, while the work that did succeed stays committed.

### The action, over one reservation

One transaction throughout.

1. **Lock the held copy** (best guess from the caller's model), then **re-read
   the reservation** under its own lock. Same order and same reasoning as
   [cancelling](cancel.md).
2. **Refuse if it is not `ready`** → `HoldNotExpirable::notReady()`.
3. **Refuse if it has not actually lapsed** → `HoldNotExpirable::stillWithinHoldPeriod()`.
4. **Expire it**: status `expired`, `copy_id` null, `expires_at` null.
5. **Fire `HoldExpired`** — before the promotion, so a reader of the two events
   sees them in the order they happened: this member's hold ended, _then_ the
   copy went to somebody else. Both are held until commit either way, so the
   ordering is about meaning, not timing.
6. **Hand the copy on** through `PromoteNextReservation`, locking the real copy
   if the re-read named a different one.

### The order of events

```mermaid
flowchart TD
    A[Scheduler fires at 00:30 Manila] --> B[ExpireHolds command]
    B --> C["lapsedBy(now): ready holds whose<br/>expires_at is before the start of today"]
    C --> D[Collect ids once, up front]
    D --> E{Next id}
    E -->|none left| Z[Log and print the summary<br/>expired / promoted / skipped / failed]
    E -->|one| F[ExpireHold::handle — its OWN transaction]
    F --> G[Lock the held copy, then<br/>re-read the reservation under lock]
    G --> H{Still ready?}
    H -->|no — collected, cancelled,<br/>or an earlier run did it| S[HoldNotExpirable<br/>counted as SKIPPED]
    H -->|yes| I{Has its last library<br/>day actually ended?}
    I -->|no| S
    I -->|yes| J[status = expired<br/>copy_id = null, expires_at = null]
    J --> K[Fire HoldExpired<br/>— this member lost it]
    K --> L[PromoteNextReservation]
    L --> M{Anyone else waiting<br/>for this title?}
    M -->|yes| N[Next member: ready, copy_id = this copy<br/>expires_at = now + 3 days]
    N --> O[Copy stays on_hold]
    O --> P[Fire ReservationReady<br/>— that member gains it]
    M -->|no| Q[Copy becomes available]
    P --> R[Commit this reservation only]
    Q --> R
    R --> E
    S --> E
    Z --> ZZ["After each commit: both emails are queued<br/>(two people, two different messages)"]
```

The thing to read off this diagram: **one expiry produces two notifications to
two different people.** The member who lost the hold gets
`HoldExpiredNotification`; the member who gains the copy gets
`ReservationReadyNotification`. That is intended, and it is why the copy never
touches the shelf in between.

## Every refusal

| Exception                                                                                | Fires when                                                                                        |
| ---------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------- |
| [`HoldNotExpirable::notReady()`](../../app/Exceptions/HoldNotExpirable.php)              | The reservation is no longer `ready` — collected, cancelled, or already expired by an earlier run |
| [`HoldNotExpirable::stillWithinHoldPeriod()`](../../app/Exceptions/HoldNotExpirable.php) | Its last library day has not ended yet                                                            |

**`HoldNotExpirable` is the one refusal in the system that does not extend
`ReservationRefused` and carries no translated message.** Nobody ever _asks_
for a hold to expire — the scheduler simply notices that one has, and the only
reader is a log. Translating it for an actor there is no actor for would be
pretending it is a message to somebody.

It refuses rather than quietly doing nothing because a silent no-op would make
"already done" look identical to "just done" — the one confusion that could
release a copy twice.

## What happens to the member

The reservation becomes `expired` and that is the end of it. They do **not** go
to the back of the queue, and they are not re-queued at all.

Quietly re-queueing them was considered and rejected. It would mean a member
who had stopped wanting the book kept a place in a queue of people who do, and
nothing would ever remove them: they would lapse, re-queue, be promoted, lapse
again, and hold up the front of the queue for one hold period every time
around. It would also take a decision that is the member's to make. A member
who still wants the book can reserve it again in one click, and then they are
in the queue _because they chose to be_.

The rule a librarian can state plainly: _if you do not collect it within three
days, the copy goes to the next person and you keep your place in no queue._

Nothing about this is a punishment. An expired reservation blocks nothing: it
does not count against `max_reservations` (only `waiting` and `ready` do), and
the member may reserve the same book again immediately.

## What else it sets off

| Event                                   | Listener                    | Result                                                                                                                                                           |
| --------------------------------------- | --------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `HoldExpired`                           | `NotifyMemberOfExpiredHold` | `HoldExpiredNotification` to the member who lost it: which book, that it has gone to the next member, and that they are **not** re-queued and must reserve again |
| `ReservationReady` (from the promotion) | `NotifyMemberOfReadyHold`   | `ReservationReadyNotification` to the member who gains it                                                                                                        |

`HoldExpiredNotification` links to the **book**, not the copy, because
`copy_id` has just been cleared on the row the event carries.

## The numbers it uses

| Number                          | Value                | Source                             |
| ------------------------------- | -------------------- | ---------------------------------- |
| How long a hold lasts           | 3 days               | `config/library.php` → `hold_days` |
| The calendar the day is read on | Asia/Manila          | `config/library.php` → `timezone`  |
| When the command runs           | 00:30, library clock | `routes/console.php`               |

## Test coverage

**[`tests/Feature/ExpireHoldTest.php`](../../tests/Feature/ExpireHoldTest.php)** — 22 tests, and
the whole-day rule gets the attention it deserves: a hold is kept through the
whole of its last library day; one expiring exactly at the start of today is
kept for the whole day; one expiring at the last instant of yesterday has run
out; a hold expiring tomorrow is refused. Then the copy handling (released,
promoted and kept `on_hold`, or shelved when nobody waits), the refusals, who
can and cannot borrow afterwards, and the command's behaviour: it reports what
it did, leaves live holds alone, **changes nothing on a second run**, skips
rather than re-releases, skips a hold collected between the select and the
expiry, keeps going when one reservation fails, and logs a summary.

Two tests carry the most weight: _three queued members, the first two let their
holds lapse, the third ends up holding the copy_ — the full chain through three
promotions; and _a member who loses a hold does not go back into the queue_,
which pins the decision above.

**[`tests/Feature/NotificationsTest.php`](../../tests/Feature/NotificationsTest.php)** (29) —
that one expiry sends two messages to two people, each in their own language.

### What is not covered

- **An expiry racing a borrow, a reservation or a cancellation across
  processes.** `ExpireHold` takes the same copy lock as all of them, and the
  argument in its docblock is that a member collecting at the exact moment the
  scheduler runs either gets the book or does not, never both. **No
  two-connection contention test drives it.** The single-process
  load-then-lock race _is_ covered. This is the largest remaining hole in the
  lock testing.
- **The schedule registration itself.** The _command_ is tested thoroughly, but
  nothing asserts that `routes/console.php` registers it at 00:30, in the
  library timezone, with `withoutOverlapping()`. Change the time to 00:30 UTC
  and every test still passes. See
  [known-gaps.md](../known-gaps.md#the-schedule-registration-is-untested).
- **Daylight saving.** Asia/Manila does not observe DST, so
  `startOfLibraryDay()` is never tested across a transition. It would need
  thought before the library clock were moved to a zone that does.
