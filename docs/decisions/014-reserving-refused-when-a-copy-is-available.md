# 014 — Reserving is refused when a copy is on the shelf

> **This is the most arguable decision in the record.** It is recorded here
> with the case against it, because it is the one most likely to be reversed.

## Context

A member opens a book's page and presses _Reserve_. At that moment a copy of
the book is sitting on the shelf, `available`.

Two coherent answers: refuse the reservation and tell them to borrow it, or
let them queue anyway.

## Decision

**Refused.** `ReserveBook` throws `CopyAvailableToBorrow` when any copy of the
book is `available`, read from the rows it has already locked.

Only `available` counts. A copy that is on loan, on hold for somebody, lost or
damaged is not one they could walk out with, so none of those block the queue.

## Why

**A reservation is a claim on a copy that is not available.** That is what the
queue is for. If a copy is on the shelf there is nothing to wait for — the
member can have the book today — and a reservation would be a queue of one for
an object nobody is holding.

**It keeps the queue meaningful.** Every entry in a reservation queue should
represent a member waiting for a copy that is genuinely out. Allowing
reservations against available copies would mix two different things in one
list: people who cannot have the book, and people who could but have not
collected it. `PromoteNextReservation` would then be promoting members to
copies that were never unavailable.

**It avoids a reservation that competes with itself.** If a member reserved an
available copy, the sensible next step would be for the system to immediately
promote them to it — set it `on_hold`, start a three-day clock, send an email.
That is a worse experience than "it is on the shelf, go and get it", and it
takes a copy out of circulation for a member who was already standing in front
of it.

**It is consistent with the borrowing rules.** A member who could not borrow
the book today — overdue loan, unpaid fine, at their limit — is refused for
_those_ reasons first and separately. So "go and borrow it" is only ever said
to someone who actually could.

## The case against — and it is real

**The member may walk to the shelf and find it gone.** Nothing reserves the
copy between being told "borrow it instead" and reaching the desk. Another
member can take it in the meantime, which is correct in itself — a shelf copy
is first come, first served — but the member who was refused has now been told
to do something that no longer works, and must come back and reserve it after
all.

This is worst exactly where it is most annoying: a member browsing from home,
told the book is available, who travels to the library to find it gone, and
whose only option is to join a queue they tried to join yesterday.

**The alternative is a "queue anyway" option**: let the member reserve even
when a copy is available, accepting that the queue then contains people who
could have borrowed. Variants include holding a copy for a short window on
request, or a "notify me if it goes out" subscription that is not a queue at
all.

**Why it was not done:** it is a product decision rather than a technical one,
and it needs an answer to what the reservation _means_ once placed — does it
hold the copy, or merely queue behind it? Both answers need UI that does not
exist, and holding the copy means a new kind of hold with its own expiry rules.
That is a feature, not a refinement.

## Consequences

**Good:**

- Reservation queues contain only members who genuinely cannot have the book.
- No copy is taken out of circulation for a member who was looking at it.
- The rule is one line to explain: _if it is on the shelf, borrow it._

**Costs:**

- **The gap described above is real and unmitigated.** A member can be sent to
  a shelf that empties before they arrive.
- **Members browsing remotely feel it most**, and that is exactly the audience
  a catalogue website serves.
- The refusal reads as an obstruction rather than help if the member has
  already tried and failed to find the copy.

**What has to stay true, if this is revisited:**

- The check reads from the **locked rows**, so whatever replaces it must keep
  that property — an availability check that disagrees with the lock would
  reintroduce the race the copy locks exist to prevent.
- Any "queue anyway" option must not let a member hold a place while a copy
  they could collect sits on the shelf indefinitely; that is the
  [013](013-holds-expire-whole-day-at-0030.md) failure mode in a new costume.

Recorded as an open question in [known-gaps.md](../known-gaps.md).
