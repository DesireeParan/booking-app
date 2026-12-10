# 017 — `.env.example` ships PostgreSQL, and the app refuses to boot without row locking

## Context

This one is recorded as a **near-miss**: nothing broke, because the
application never ran anywhere but on PostgreSQL. It is written down because
the gap between what the documentation promised and what a fresh clone
actually did was large, silent, and sitting in the repository for the whole of
Phases 0–4.

[Decision 003](003-postgresql-on-supabase-session-pooler.md) chose PostgreSQL
and said why: **the entire correctness story of this application is row
locks.** Six actions — `BorrowBook`, `ReturnBook`, `RenewLoan`, `ReserveBook`,
`CancelReservation`, `ExpireHold` — call `lockForUpdate()`, and every
circulation rule rests on those calls ordering concurrent desks against each
other.

Laravel ships configured for SQLite, and `.env.example` was never changed. So:

- `README.md` said "It runs on PostgreSQL."
- `docs/testing.md` said the same.
- `decision 003` said the same, at length.
- `.env.example` shipped `DB_CONNECTION=sqlite`, with the Postgres lines
  commented out.

## What it was

A fresh clone — `git clone`, `cp .env.example .env`, `php artisan migrate` —
boots on SQLite. Everything appears to work.

It does not work. `Illuminate\Database\Query\Grammars\SQLiteGrammar`:

```php
protected function compileLock(Builder $query, $value)
{
    return '';
}
```

**The lock compiles to the empty string.** Not an error, not a warning, not a
deprecation: the `select ... for update` becomes a plain `select`, succeeds,
and locks nothing. Every one of the six actions still runs its transaction,
still reads the row, still writes the row, and has no exclusivity whatsoever.

## Why it was wrong

Three things made this worse than an ordinary misconfiguration.

**The failure is invisible by construction.** A missing database raises a
connection error on the first query. A missing table raises a SQL error. A
discarded lock raises nothing at all — the only evidence is two members
holding the same copy, discovered days later at a desk, with no log line
pointing anywhere near the cause.

**The test suite could not catch it.** `phpunit.xml` sets
`DB_CONNECTION=pgsql` regardless of what `.env` says, and `tests/TestCase.php`
refuses to run against anything whose name does not end in `_test`. Both are
right — tests must never touch the real database — but together they mean the
suite is **structurally incapable** of noticing that `.env.example` points
somewhere else. A full green run proved nothing about the file a new developer
would actually copy. 560 passing tests and the default configuration was
wrong.

**It contradicted three documents that were themselves correct.** The usual
protection against a bad default is that someone reads the setup guide and
notices. Here the setup guide, the testing guide and the decision record all
said PostgreSQL, so anyone who read them would conclude they were already on
it. Documentation agreeing with itself and disagreeing with the code is the
case where more documentation does not help.

## What it would have cost

Nothing happened, because the only database ever used was the Supabase one. The
cost is what it would have been had someone cloned and run it:

- **Two members handed the same copy.** Two desks returning the same loan, or
  a borrow racing a reservation promotion, both succeed. `copies.status` ends
  up describing one of the two outcomes and the other is simply lost.
- **A member with a fourth book out.** The member-row lock in `BorrowBook` is
  what makes `max_active_loans` a limit rather than a suggestion. Without it,
  two simultaneous borrows both read "2 active loans" and both proceed.
- **A copy promoted to two different members.** `PromoteNextReservation`'s
  conditional claim still works (it is an `UPDATE ... WHERE`, not a lock), but
  the surrounding copy lock does not, so the orderings decision 016 reasons
  about no longer hold.
- **Catalogue search on a different code path.** `Book::scopeSearch()` picks
  `like` rather than `ilike` off pgsql, so search is tested in production shape
  and run in another.

The expensive part is not the bugs; it is that each one is a **silent data
corruption discovered by a human at a desk**, with no stack trace and no log
line, against an application whose test suite is green.

## Decision

Two changes.

**1. `.env.example` ships PostgreSQL**, in the Supabase session-pooler shape
with placeholder values, carrying a comment that says why SQLite is not an
option and pointing at decision 003. Placeholders only: no real credentials in
a committed file. The transaction pooler (port 6543) is called out as the one
to avoid, since the port is the only visible difference and the consequence is
exactly the lock behaviour this decision is about.

**2. The application refuses to boot in production on a driver that discards
locks**, and warns everywhere else. In `AppServiceProvider`, beside the
existing `prohibitDestructiveCommands` rail:

```php
if (app()->isProduction()) {
    throw new RuntimeException($message);
}

Log::warning($message);
```

## Why — and why asymmetric

The fix for a bad default is a good default. The fix for a **silent** failure
is to make it loud, and that is a separate change: `.env.example` only helps
someone who copies it, and says nothing about a `DB_CONNECTION` set from a
deploy panel, a container env var, or a `.env` written before this change.

**Why it throws in production.** This is the one place where the failure mode
is real members losing real books, and where nobody is watching a console. A
warning in production is a line in `storage/logs/laravel.log` that is read for
the first time during the incident it predicted. Refusing to boot converts an
undetectable correctness failure into a deployment that fails immediately,
loudly, and before a single member is affected — the trade this application
should always take, because the alternative is not "degraded service" but
"wrong data, silently".

**Why it only warns elsewhere.** The obvious implementation throws everywhere,
and it is wrong. A fresh clone has no database configured yet, and
`php artisan key:generate` is the step that makes one configurable — a guard
that threw in `local` would stop the command needed to fix the condition it
is complaining about. It would also break `composer install` scripts and any
tooling that boots the framework without a database. The guard would be
disabled within a day, which is worse than not having it.

**Why the check is the driver, not the database.** The guard asks the one
question it can answer honestly: does this driver's grammar emit a lock?
`pgsql`, `mysql`, `mariadb` and `sqlsrv` do; `sqlite` does not. It deliberately
does **not** demand PostgreSQL, even though this application does need
PostgreSQL for `ILIKE` and JSON operators, because those are different claims
with different consequences and a guard that conflated them would be refusing
to boot for reasons it had not actually checked.

### What was rejected

**A `migrate` hook or an artisan command.** Checks at migration time miss a
connection changed after deployment, and a command only runs when someone
remembers to run it.

**Asserting in the actions themselves.** Checking the driver inside
`BorrowBook` would catch it at exactly the moment it matters — and would put
an infrastructure concern in six business-rule classes, and raise it for the
first time while a member is standing at a desk. Boot time is the right
moment: before anything can go wrong rather than during.

**A `config/database.php` default change.** `'default' => env('DB_CONNECTION',
'sqlite')` is framework-shipped and changing it only moves the same silent
fallback one file over.

## Consequences

**Good:**

- A fresh clone runs on the database the documentation describes.
- A production deployment on a lock-discarding driver fails at boot instead of
  corrupting data quietly.
- The two correctness rails in `AppServiceProvider` now read as one idea:
  production refuses the operations that would silently destroy data.

**Costs:**

- A new environment variable surface in `.env.example` that a developer must
  fill in before anything runs. This is the point, but it is still friction
  that `DB_CONNECTION=sqlite` did not have.
- `DRIVERS_WITH_ROW_LOCKING` is a hardcoded list mirroring a fact about
  Laravel's query grammars. If a future Laravel adds a driver, the list needs
  updating, and a correct driver would be refused until it is. The alternative
  — inspecting the grammar at runtime — binds the application to framework
  internals more tightly than a four-element list is worth.

**What has to stay true:**

- The guard must stay asymmetric. Making it throw everywhere will get it
  deleted.
- `.env.example` must never carry real credentials. The project ref in
  `DB_USERNAME` is part of the pooler's routing, not a secret, and the password
  stays a placeholder.

## Tested

Eight tests in
[`RowLockingGuardTest`](../../tests/Feature/RowLockingGuardTest.php) cover both
halves: production throws and names the driver, non-production warns once,
every lock-capable driver is allowed, and a supported driver says nothing at
all.

Verified by mutation — downgrading the production throw to a warning, adding
`sqlite` to the allowed list, dropping the warning, and making the guard throw
in every environment were each applied and each turned the suite red.

The thing this decision is _about_ — `.env.example` itself — **remains
untested, and cannot be tested by this suite**, for the reason given above:
`phpunit.xml` overrides the connection by design. That is recorded in
[known-gaps.md](../known-gaps.md).
