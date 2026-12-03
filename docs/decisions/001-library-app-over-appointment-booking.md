# 001 — A library app, not appointment booking

## Context

The project began as a generic "booking app" — the repository is still called
`booking-app` and the Laravel package name is still
`laravel/blank-vue-starter-kit`. The original idea was appointment booking:
slots, a calendar, a provider, a customer.

Before any domain code was written, the question was which domain would
actually exercise the things worth learning: transactions, row locks,
scheduled work, queued mail, and rules that have to hold through more than one
entry point.

## Decision

Build a **library circulation system** — catalogue, borrowing, reservations,
fines, holds — instead of appointment booking.

## Why

Appointment booking is mostly a calendar problem. The hard part is slot
arithmetic and timezone display, and once a slot is taken it is taken; there is
very little **state that moves between people**.

A library has that state in abundance, and it is what makes the interesting
bugs possible:

- **A physical object with a lifecycle.** A copy is on the shelf, out, held,
  lost. Every transition has rules, and two people can try the same transition
  at the same instant.
- **A queue that has to be fair.** Reservations have an order, that order must
  survive cancellations and expiries, and somebody always has to be chosen when
  a copy comes free. This is the source of nearly every lock in the system.
- **Money that accrues over time.** Fines mean date arithmetic that a member
  will dispute, which forces the calendar question to be answered properly
  rather than hand-waved.
- **Work with no actor.** Holds expire because time passed, not because anyone
  did anything. That demands scheduled commands, idempotence, and claims.

Appointment booking would have produced a CRUD application with a date picker.
The library produced
[six distinct flows](../process/), five of which take row locks and three of
which can promote a stranger to a copy.

The domain is also familiar enough that the _rules_ need no explaining —
anybody understands "you cannot borrow a fourth book if you already have
three" — so the writing could be about how the rule is enforced rather than
about what it means.

## Consequences

**Good:**

- Every mechanism worth learning had a natural reason to exist. Nothing is
  demonstrated for its own sake.
- The rules are explainable to a non-programmer, which made it possible to
  judge whether a design was _defensible at the desk_ rather than merely
  correct. That test settled several decisions —
  [008](008-calendar-days-on-the-library-clock.md),
  [013](013-holds-expire-whole-day-at-0030.md) — more cleanly than any
  technical argument would have.

**Costs:**

- The repository, the composer package name and several paths still say
  "booking". Renaming them is churn with no benefit, so it has not been done.
  If you cloned this expecting appointments, this file is why.

**What has to stay true:**

- The book-versus-copy distinction. Most of the schema and all of the hold
  logic depend on a reservation being for a _title_ while a loan is for an
  _object_. See
  [architecture.md](../architecture.md#the-book-versus-copy-distinction).
