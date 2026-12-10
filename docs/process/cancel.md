# Cancelling a reservation

## What it is

A member gives up their claim on a book. What that means depends entirely on
how far the reservation had got:

- **A `waiting` reservation** is just a place in a queue. Cancelling it removes
  a row and touches no physical object.
- **A `ready` reservation** has a copy sitting at the desk under the member's
  name. Cancelling it gives that copy back, and the copy must go somewhere —
  to the next member in line, or to the shelf.

That second case is why this flow matters: it is one of the three paths that
frees a copy, and it must behave exactly like the other two.

## Trigger

Started by **the member, or by staff on their behalf**. Two entry points, both
calling [`App\Actions\CancelReservation`](../../app/Actions/CancelReservation.php):

| Entry point                    | Route / operation                                                   | Authorized by                            |
| ------------------------------ | ------------------------------------------------------------------- | ---------------------------------------- |
| The member's reservations page | `DELETE /my/reservations/{reservation}` (`my.reservations.destroy`) | `ReservationPolicy::cancel`              |
| GraphQL                        | `cancelReservation(reservationId: ID!)`                             | `@guard` + `@canFind(ability: "cancel")` |

**Unlike renewing, staff are not given a separate ability here.** One policy
method covers both: `ReservationPolicy::cancel` allows the member who placed
it and any staff member. Cancelling takes nothing from a member that a
librarian could not already do at the desk, and it has no rule for staff to be
exempt from, so a second ability would be ceremony.

Member A cancelling member B's reservation gets 403 on the web route. Over
GraphQL, a reservation that does not exist and one that is not yours produce
the _same_ unauthorized error, so ids cannot be probed.

## The walkthrough

One transaction throughout.

**1. Lock the copy this reservation appears to hold — before re-reading the
reservation.**

```php
$copy = $this->lockHeldCopy($reservation);   // null when copy_id is null
$locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();
```

The copy id comes from the caller's model, which may be stale, so this is only
a **best guess** at which row will matter. Taking it first is still what orders
this transaction against a return, a renewal or another cancellation of that
copy — the same reasoning as every other action here: everything that moves a
copy between members takes the copy's lock.

A `waiting` reservation holds no copy, so there is nothing to lock and nothing
to hand on; only the row's own lock is taken.

**2. Refuse if the reservation is already finished.**

```php
if (! in_array($locked->status, ReserveBook::LIVE_STATUSES, true)) {
    throw ReservationAlreadyFinished::forActor($actor);
}
```

A reservation that is already `fulfilled`, `expired` or `cancelled` cannot be
cancelled — there is nothing left to give up. The check runs against the row
**re-read under its lock**, so a model loaded a moment earlier does not count.
This is what makes a stale page harmless: a member clicking "cancel" on a
reservation that was promoted and collected while they were reading gets a
clean refusal, not a double release.

**3. Remember what it was holding, then close it.**

```php
$wasHolding = $locked->status === ReservationStatus::Ready ? $locked->copy_id : null;

$locked->update([
    'status'     => ReservationStatus::Cancelled,
    'copy_id'    => null,
    'expires_at' => null,
]);
```

`$wasHolding` is read from the locked row, not from the caller's model. Only a
`ready` reservation was keeping a copy from anyone else.

**4. Hand the copy on, if there was one.**

```php
if ($wasHolding !== null) {
    $heldCopy = $copy !== null && $copy->getKey() === $wasHolding
        ? $copy                                        // the guess was right
        : BookCopy::query()->whereKey($wasHolding)->lockForUpdate()->firstOrFail();

    $this->promoteNextReservation->handle($heldCopy, now());
}
```

If the re-read names a different copy from the one guessed in step 1 — because
the reservation was promoted between being loaded and being locked — the real
one is locked too. The common case takes one lock; the rare one takes two.

`PromoteNextReservation` then decides, exactly as a return does:

- **Somebody else is waiting** → the next member is promoted: `ready`,
  `copy_id` set to that copy, `expires_at` 3 days out. The copy **stays
  `on_hold`** — it moves from one member's hold to the next and **never touches
  the shelf in between**.
- **Nobody is waiting** → the copy becomes `available` and goes back on the
  shelf.

### Why this is the same code as a return

It is literally the same class. `ReturnBook`, `CancelReservation` and
`ExpireHold` all call
[`PromoteNextReservation`](../../app/Actions/PromoteNextReservation.php), which
was extracted from `ReturnBook` rather than copied.

Two implementations of "who gets this copy next" would be free to drift apart,
and the failure that drift produces is a quiet one: a copy shelved while
somebody is still queueing for it, found weeks later by a member asking why
they were never called. Having one implementation also means the
`ReservationReady` event fires from one place, so every promotion reaches its
member whichever of the three paths caused it.

## Every refusal

| Exception                                                                           | Fires when                                               | Shown on field |
| ----------------------------------------------------------------------------------- | -------------------------------------------------------- | -------------- |
| [`ReservationAlreadyFinished`](../../app/Exceptions/ReservationAlreadyFinished.php) | The reservation is `fulfilled`, `expired` or `cancelled` | `reservation`  |

That is the only one. Extends `ReservationRefused`; the message is translated
for the person who asked.

## What else it sets off

| Event              | Fired when                                                     | Listener                  | Result                                                |
| ------------------ | -------------------------------------------------------------- | ------------------------- | ----------------------------------------------------- |
| `ReservationReady` | A `ready` hold was cancelled **and** somebody else was waiting | `NotifyMemberOfReadyHold` | `ReservationReadyNotification` to the **next** member |

Cancelling a `waiting` reservation sets off nothing at all. The member who
cancels is never notified — they did it themselves.

So a cancellation can quietly cause an email to a completely different person,
which is the intended behaviour and worth remembering when reading logs.

## The numbers it uses

| Number                                  | Value  | Source                             |
| --------------------------------------- | ------ | ---------------------------------- |
| How long the _next_ member's hold lasts | 3 days | `config/library.php` → `hold_days` |

None of the reservation limits are re-checked here — cancelling only ever
reduces what a member holds.

## Test coverage

**[`tests/Feature/ReserveBookTest.php`](../../tests/Feature/ReserveBookTest.php)** — the cancel
half of its 41 tests: cancelling a waiting reservation touches no copy;
cancelling a ready hold with somebody waiting promotes the next member and
**keeps the copy on hold**; with nobody waiting the copy goes back on the
shelf; an already-finished reservation is refused with nothing written; a
stale model that still looks live is not trusted; **a reservation promoted
between being loaded and being locked is cancelled and its copy freed** (the
two-lock path in step 4); that cancelling frees the copy through the same code
a return does; and the full authorization matrix across both doors — own
reservation yes, another member's 403, staff for anybody, and GraphQL giving
the same error for "does not exist" as for "not yours".

**[`tests/Feature/MyReservationsTest.php`](../../tests/Feature/MyReservationsTest.php)** (5) and
**[`ReservationPolicyTest.php`](../../tests/Feature/ReservationPolicyTest.php)** (1) — the page
and the policy.

The "promoted between being loaded and being locked" test exists because a
**mutation survivor** pointed at it: the pre-locked copy guard in step 4 had no
test at all, and mutating `&&` to `||` crashes on null once that path is
driven. See
[testing.md](../testing.md#survivors-that-were-real-and-the-tests-that-killed-them).

### What is not covered

- **A cancellation racing a return or an expiry across processes.** All three
  take the copy lock and promote through the same action, and the
  load-then-lock race _is_ covered inside one process — but there is no
  two-connection contention test driving `CancelReservation` against the
  others.
- **Two members cancelling holds on the same copy at once.** Not possible by
  construction (one copy, one ready reservation), but nothing asserts the
  invariant.
- **Deadlocks**, as everywhere: the lock order is argued, not tested.
