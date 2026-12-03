# 016 — Claim, then send, and release the claim when the send fails

## Context

`ReservationReadyNotification` — "your book is ready to collect" — is the
message the whole hold rule rests on. `expires_at` starts counting at
promotion, so **a member who is not told is losing a hold they never knew they
had**, and under [013](013-holds-expire-whole-day-at-0030.md) they are not
re-queued when it lapses.

Queues redeliver. A retried job, a redelivered message, or two workers
resolving the same promotion can all run the sending code twice. Something has
to make it idempotent.

Two orderings are possible: **record that you sent, then send** (claim-then-send),
or **send, then record that you sent** (send-then-record).

## Decision

**Claim first, in one conditional statement, then send. Release the claim if
the send fails for good.**

```sql
update reservations set notified_at = now()
 where id = ? and notified_at is null
```

Zero rows matched means somebody already told this member, and nothing is sent.
The claim is written by
[`NotifyMemberOfReadyHold`](../../app/Listeners/NotifyMemberOfReadyHold.php) —
the listener that does the telling — not by the action that promotes.

When the job exhausts its attempts, `failed()` sets `notified_at` back to null
(`App\Notifications\Concerns\ReleasesItsClaim`), so the member can be told
**late rather than never**.

The same pattern covers `loans.overdue_notice_sent_at` (released) and
`loans.due_reminder_sent_at` (deliberately not —
[015](015-repeated-overdue-notices-single-due-soon-reminder.md)).

## Why

### Why claim-then-send, and why send-then-record was rejected

**Send-then-record leaves a gap in which a duplicate is not merely possible but
likely.** The job sends the email, then writes the column. A crash, a timeout,
or a redelivery between those two steps means the email went out and the record
did not — so the next run sends it again. The failure mode is _guaranteed_
duplicates on exactly the retries that queues exist to perform.

**Claim-then-send inverts which failure you get.** The column is written
first, so a crash between the two steps means the record exists and the email
did not: a **miss** rather than a duplicate. That is the wrong trade on its own
— which is what the release is for.

**The claim must be one statement, not a read then a write.** "Has this member
been notified?" followed by "mark them notified" has a gap in the middle that
two workers can both pass through. One conditional `UPDATE` has no gap:
**the database arbitrates, not the application.**
[`NotifyClaimContentionTest`](../../tests/Concurrency/NotifyClaimContentionTest.php)
observes the second worker blocked on that exact statement in
`pg_stat_activity`, and once the first commits, the second finds the claim
taken and sends nothing — exactly one `notifications` row exists afterwards.

### Why the claim is released on failure

Claiming before sending makes a duplicate impossible and, by itself, makes a
miss possible. For this message a miss is far worse, and not by a little:

- **A duplicate** is two emails about one book. The member is briefly confused
  about whether there are two copies, looks at `/my/reservations`, and sees
  one hold.
- **A miss** is a member who is never told at all. `expires_at` is already
  running against them, so the hold lapses uncollected, and they are **not put
  back in the queue**. They lose the copy _and_ their place in line, with no
  warning, and nothing in the application records that they were never reached.

Three details of the release are deliberate:

- **It fires only after the last attempt.** The three retries in
  `RetriesQuietly` (1, 5 and 15 minutes) happen first, so a mail server that is
  merely restarting is ridden out without the claim moving. A claim released
  _between_ attempts would let a second worker send while the first was still
  trying.
- **Only the `mail` channel releases.** Laravel queues one job per channel. The
  database row is for an in-app page nobody has built; the email is what
  reaches a member who is not looking at the site. Mail failing while the row
  was written _is_ a member who was never told. The reverse is not.
- **It releases only while the hold is still `ready`.** A reservation since
  expired or cancelled has nothing to tell anybody about, and clearing its
  column would arm a "your book is ready" for a copy that has moved on.

## Reversed — the column changed meaning

**`notified_at` was originally written by `PromoteNextReservation`**, at the
moment of promotion, and **read by nobody**. It was a record of a _promotion_
wearing the name of a _message_.

**What that cost:** the duplicate it looks like it prevents was never
prevented. Because the column was already set by the time any sending code ran,
there was nothing for a second send to check itself against — a redelivered job
would simply send a second "your book is ready" for the same hold, and the
member has no way to tell whether that means one copy or two.

**What changed:** the write moved to the listener that actually tells the
member, and became conditional. `PromoteNextReservation` now explicitly does
_not_ write it, with a comment saying why. The hold clock was never affected:
`expires_at` is still set at promotion, because that is when the copy starts
being held.

**What was learned:** _a column named for an event should be written by the
code that performs that event._ A field set somewhere convenient and read
nowhere is not a safeguard — it is a name that makes you believe you have one.

> This reversal is why three passages in
> [business-rules.md](../business-rules.md) still said promotion sets
> `notified_at`. Corrected as part of this documentation pass; see
> [known-gaps.md](../known-gaps.md#documentation-that-disagreed-with-the-code).

## Consequences

**Good:**

- A redelivered or retried job cannot email a member twice about one hold,
  proven across two real processes.
- A send that fails normally is retried three times and then hands the claim
  back, so the member is told late rather than never.
- The claim is **per promotion, not per member**: a member whose hold lapses
  and who reserves again gets a new row with a null column and is told again.
  That is correct — it is a different hold.

**Costs:**

- **A process killed outright strands the claim.** `failed()` is code in the
  worker, so a `SIGKILL`, an OOM kill, a power cut or an evicted container
  between the claiming `UPDATE` and the job being committed to the queue runs
  neither the send nor the release. The row says notified, no job exists, and
  that member is never told. The window is one `UPDATE` and one job insert —
  small, but not zero, and **nothing currently detects it**.
- **Each message needed its own decision** about whether to release, which is
  three decisions rather than one rule.
- Releasing is per-channel, which is subtle and surprises people reading logs.

**The two honest fixes, both deferred rather than rejected:**

- **A reconciliation pass** — a scheduled command finding rows claimed more
  than a few minutes ago with no matching `notifications` row and no job on the
  queue, and re-arming them. This is the real fix and it is not expensive, but
  it needs a reliable way to ask "is there still a job for this", which the
  database queue driver can answer and others cannot.
- **Transactional enqueueing** — claim and enqueue in one transaction, so a
  kill rolls back both. The queue connection would have to be the same database
  — it is today (`QUEUE_CONNECTION=database`) — buying correctness at the cost
  of tying the queue driver to a business rule.

Recorded in [known-gaps.md](../known-gaps.md#the-claim-then-die-window).

**What has to stay true:**

- The claim stays **one conditional statement**. Never read-then-write.
- The claim is written by the code that sends, never by the code that promotes.
