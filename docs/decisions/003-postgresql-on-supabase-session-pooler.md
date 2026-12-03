# 003 — PostgreSQL, Supabase as database only, session pooler not direct connection

## Context

Laravel ships with SQLite configured by default. The application needed a
database for development that would behave like a real one, and a decision
about how much of a hosted platform to adopt.

Supabase offers a managed PostgreSQL instance plus auth, storage, realtime,
row-level security and generated APIs. It also offers several ways to connect:
a direct connection to the database, a **session-mode** pooler, and a
**transaction-mode** pooler (Supavisor, port 6543).

## Decision

Three parts:

1. **PostgreSQL**, not SQLite, as the application database.
2. **Supabase as a database and nothing else.** No Supabase auth, no storage,
   no realtime, no row-level security, no generated API. Laravel owns all of
   it.
3. **Connect through the session pooler**, not the direct connection and not
   the transaction pooler.

## Why

### PostgreSQL over SQLite

The entire correctness story of this application is row locks. `FOR UPDATE` is
what makes two desks returning the same loan take turns, and **SQLite does not
have it** — the statement parses and does nothing. An application developed on
SQLite would have every lock in it silently inert, and would appear to work
perfectly until it ran on something that enforced them.

Postgres also differs in ways the code actually relies on: `ILIKE` for
case-insensitive catalogue search, JSON operators for the per-locale
`description` column, stricter id type checking, and real transaction
isolation.

### Supabase as a database only

Every Supabase feature beyond the database has a Laravel equivalent already in
use. Adopting the platform's version would mean two systems owning the same
concern:

- **Auth.** Fortify already issues sessions and Sanctum already issues tokens.
  Supabase auth would put the identity of a member outside the database that
  stores their loans, and `users.locale`, `users.role` and the whole policy
  layer read from that row.
- **Row-level security.** The rules here are not row-visibility rules; they are
  multi-row invariants ("fewer than three active loans", "nobody else is
  waiting"). RLS cannot express them, so they would still live in actions —
  and a second enforcement layer that only covers some of the rules is worse
  than one that covers all of them.
- **Realtime and storage.** Nothing needs them yet.

Keeping Supabase to one role means the application is portable to any Postgres,
and nothing about the system's behaviour depends on a vendor.

### The session pooler, not the others

**Not the direct connection** (the original choice — see below).

**Not the transaction pooler.** In transaction mode a connection is handed back
to the pool at the end of every _statement group_, so a session's state does
not survive across a transaction boundary the way the application expects.
Prepared statements and session-level settings become unreliable, and —
critically here — **the behaviour of locks held across a transaction is exactly
the thing a transaction-mode pooler is entitled to disturb.** An application
whose correctness rests on `SELECT … FOR UPDATE` should not be the one
experimenting with that.

The session pooler keeps one real backend connection per client session for its
whole life, so transactions and locks behave as they do against a direct
connection, while still bounding how many backends the database has to carry.

## Reversed — direct connection → session pooler

**The original choice was the direct connection**, on the reasoning that fewer
moving parts between the application and the database is better, and that a
pooler is something to add when connection count becomes a problem.

**What forced the change:** the direct connection was not reliably reachable
from the development environment — Supabase's direct endpoint is IPv6-only on
the free tier, and the network in use could not route to it. The session pooler
is reachable over IPv4.

**What it cost:** some time lost to a failure that looked like a credentials or
firewall problem rather than an address-family problem, because the error was a
generic connection timeout.

**What was learned:** the pooler choice is not a performance decision, it is a
_correctness_ decision, and the three options are not interchangeable. Having
had to think about it, the session pooler would now be the first choice anyway
— the transaction pooler is the one to stay away from while locks matter.

## Consequences

**Good:**

- Locks, `ILIKE` and JSON operators behave in development exactly as they will
  in production.
- The application depends on PostgreSQL, not on Supabase. Moving to any other
  Postgres host is a connection-string change.
- Laravel owns identity, authorization and language in one place.

**Costs:**

- A Postgres instance has to exist to run anything, locally or hosted. SQLite
  would have needed nothing.
- **The test suite needed its own answer**, because the hosted database must
  never be touched by tests. That is
  [decision 004](004-tests-on-real-postgres.md).
- **Nothing is tested against the pooler.** The concurrency tests talk to
  PostgreSQL directly, so anything pooler-specific is unproven. Recorded in
  [known-gaps.md](../known-gaps.md).

**What has to stay true:**

- **Never point anything at the hosted database that writes schema.** The test
  suite refuses to start unless the database name ends in `_test` and `DB_URL`
  is empty, precisely because a `migrate:fresh` against Supabase would be
  unrecoverable.
- If the connection is ever moved to the transaction pooler, every lock in
  [process/](../process/) needs re-examining first.

> **Since resolved.** `.env.example` shipped `DB_CONNECTION=sqlite` with the
> Postgres lines commented out for the whole of Phases 0–4, so a fresh clone
> booted on SQLite — where every lock in this application is a silent no-op.
> It now ships the session-pooler shape, and the application refuses to boot
> in production on a driver that discards locks. The near-miss is recorded in
> [decision 017](017-refuse-to-boot-without-row-locking.md).
