# 004 — Tests run on real PostgreSQL, not SQLite

## Context

Laravel's conventional test setup uses an in-memory SQLite database. It is
fast, needs nothing installed, and works on any machine — which is why it is
the default and why this project started with it.

The application itself runs on PostgreSQL
([decision 003](003-postgresql-on-supabase-session-pooler.md)), and its
correctness rests almost entirely on row locks.

## Decision

The whole suite runs against a **real PostgreSQL instance**, in a throwaway
Docker container on port 5433. There is no SQLite anywhere in the test path.

Three suites, each with its own database handling:

| Suite       | Directory           | Handling                                                      |
| ----------- | ------------------- | ------------------------------------------------------------- |
| Unit        | `tests/Unit`        | none                                                          |
| Feature     | `tests/Feature`     | `RefreshDatabase` — each test in a transaction, rolled back   |
| Concurrency | `tests/Concurrency` | `DatabaseTruncation` — commits for real, tables emptied after |

## Why

**`FOR UPDATE` does nothing in SQLite.** It parses and is ignored. Every lock
in this application — the copy lock that orders a return against a renewal, the
member lock that stops a fourth loan, the book-copies lock that makes reserving
and renewing mutually exclusive — would be tested by a suite that cannot
observe whether they are there at all. A test asserting "the second transaction
was refused" would pass on SQLite whether the lock existed or not, which makes
it worse than no test: it is a green check over an unverified claim.

**Other differences the code actually depends on:**

- `ILIKE` for case-insensitive catalogue search. `Book::scopeSearch()` picks
  `ilike` on pgsql and `like` elsewhere — so on SQLite the search tests
  exercise a _different code path_ from production.
- JSON operators for the per-locale `description` column.
- Id type checking. Postgres rejects things SQLite quietly coerces, which is
  exactly what [`BadIdInputTest`](../../tests/Feature/BadIdInputTest.php) is
  for.
- Real transaction isolation and real deadlock behaviour.

**The Concurrency suite is impossible without it.** Those tests start a second
PHP process with its own connection and race it against the test for a row
lock, then observe the waiter blocked in `pg_stat_activity`. None of that
exists on SQLite. These are the only tests that prove the locking rules hold,
so a setup that cannot run them would have left the most important claims in
the system unverified.

## Reversed — SQLite → PostgreSQL

**The original setup was SQLite**, following the Laravel default.

**What forced the change:** writing the first lock-contention test. The
intended proof — start a second connection, watch it block, commit, watch it
decide on the committed state — has no meaning on SQLite, because the second
connection never blocks and the first never held anything.

**What it cost:** the suite now needs Docker. Running the tests on a fresh
machine is `docker run` once, plus `docker start` after every reboot, and a
developer who skips it gets `SQLSTATE[08006] … Connection refused` rather than
a passing run. That friction is real and recurring.

**What was learned, and it generalises:** _a test that cannot observe the thing
it claims to prove is not a weak test, it is a false one._ The SQLite suite
would have reported green on an application with every lock deleted. That same
lesson shows up again in the vacuous N+1 test and in PHPStan exiting non-zero
on a crash — all three are in [testing.md](../testing.md#things-this-project-learned-the-hard-way).

## Consequences

**Good:**

- Locks, `ILIKE`, JSON operators and id handling are tested as they actually
  behave.
- The Concurrency suite exists, runs in CI, and is _proven_ to run in CI — a
  business-rule probe on the `ci-failure-proof` branch failed
  `BorrowLockContentionTest`, which is direct evidence it is not being
  skipped.
- The test database is thrown away and rebuilt freely, so no test has to be
  careful about leftover state.

**Costs:**

- **Docker is a prerequisite.** Documented in [testing.md](../testing.md) and
  in the root README, with the exact failure message, because it is the first
  thing that goes wrong for anybody new.
- **The suite is slower** than in-memory SQLite.
- **Ids never start at 1.** Tables are not reset between tests, so sequences
  keep climbing. That hid a real bug — `$alreadyTried = 0` mutated to `1`
  skips reservation id 1, invisible in the suite but fatal on a freshly
  migrated database. It is now killed by a test that creates that row with an
  explicit id. See [testing.md](../testing.md#ids-never-start-at-1).

**What has to stay true:**

- **The suite must never touch a real database.** `tests/TestCase.php` refuses
  to start unless the database name ends in `_test` and `DB_URL` is empty, and
  the concurrency worker processes repeat the same check. That guard is not
  optional: these tests run `migrate:fresh` and truncate tables.
- Concurrency tests must stay in CI. They are the only proof the locks hold.
