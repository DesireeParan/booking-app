# Testing

The test suite runs on **PostgreSQL**, the same engine as production, not on
SQLite. Row locks (`FOR UPDATE`), `ILIKE`, JSON operators, id type checking and
transaction behaviour all differ between the two, and a suite that passes on
SQLite says nothing about them.

The test database is separate from the application's database and is thrown
away and rebuilt freely. It is never the Supabase database.

Why PostgreSQL rather than SQLite, and what the reversal cost, is
[decision 004](decisions/004-tests-on-real-postgres.md). For the rest of the
documentation, start at [README.md](README.md).

**If you are about to write a test, read
[Things this project learned the hard way](#things-this-project-learned-the-hard-way)
first.** Five of the six lessons there are about tests that passed while
proving nothing.

## Start the test database

You need Docker. Start the container once:

```bash
docker run -d --name library-test-pg \
  -e POSTGRES_PASSWORD=postgres \
  -e POSTGRES_DB=library_test \
  -p 127.0.0.1:5433:5432 \
  postgres:17
```

That gives the defaults `phpunit.xml` expects:

| Setting  | Default        | Environment variable |
| -------- | -------------- | -------------------- |
| Host     | `127.0.0.1`    | `DB_HOST`            |
| Port     | `5433`         | `DB_PORT`            |
| Database | `library_test` | `DB_DATABASE`        |
| User     | `postgres`     | `DB_USERNAME`        |
| Password | `postgres`     | `DB_PASSWORD`        |

Then run the tests as usual:

```bash
php artisan test --compact
```

The first run creates every table (`migrate:fresh`) inside `library_test`. Nothing
else needs setting up and nothing touches your `.env` database.

### If the container is not running

The tests fail straight away with a connection error such as
`SQLSTATE[08006] ... Connection refused` on port 5433. Fix it with:

```bash
docker ps -a --filter name=library-test-pg   # is it there, and is it Up?
docker start library-test-pg                  # it exists but is stopped
```

If `docker ps -a` shows nothing, run the `docker run` command above. After a
machine restart the container is stopped, so `docker start` is all it needs. To
start over with an empty database, remove it with `docker rm -f library-test-pg`
and run it again.

### Using a different Postgres

Set the variables from the table, in your shell or in CI, before running the
tests. A variable that is already set always wins over the default in
`phpunit.xml`. In GitHub Actions, `.github/workflows/tests.yml` starts a
Postgres service on the same port, so no override is needed there.

## Safety: the suite will not run against a real database

The tests rebuild the schema and empty tables. `tests/TestCase.php` therefore
refuses to start unless the database name ends in `_test` and `DB_URL` is empty.
If your shell exports `DB_DATABASE` or `DB_URL` for a real database, the run
stops with an error before any query runs. The concurrency worker process
(below) repeats the same check.

## The suites

| Suite       | Directory           | Database handling                                                                     |
| ----------- | ------------------- | ------------------------------------------------------------------------------------- |
| Unit        | `tests/Unit`        | none                                                                                  |
| Feature     | `tests/Feature`     | `RefreshDatabase`: every test runs inside a transaction that is rolled back           |
| Concurrency | `tests/Concurrency` | `DatabaseTruncation`: the test commits for real and the tables are emptied afterwards |

Run one of them with `php artisan test --testsuite=Concurrency`.

## What the lock test proves

`tests/Concurrency/BorrowLockContentionTest.php` uses two real connections. The
Feature tests cannot, because everything they write sits inside an uncommitted
transaction that no other connection can see.

How it works:

1. The test lends a copy with the real `BorrowBook` action inside a transaction
   it keeps open. The action's row locks and its writes are held.
2. It starts `tests/Concurrency/borrow-worker.php` in a separate PHP process.
   That process has its own database connection and calls `BorrowBook` for the
   same copy (or, in the second test, for the same member).
3. The test polls `pg_stat_activity` until it sees the worker's connection
   blocked on a lock, and checks the blocked statement is a `select ... for update`
   on the expected table. This is the proof that it waited.
4. The test commits. The worker wakes up, re-reads the row and reports back.
   It must have been refused (`CopyNotAvailable`, or `BorrowLimitReached` for
   the member test), and only one loan may exist.

**It proves:** the `lockForUpdate()` calls in `BorrowBook` make a second
transaction wait, and the waiter then sees what the first one committed. Delete
the copy lock and the first test fails. Delete the member lock and the second
fails.

**It does not prove:**

- That no other interleaving is wrong. It checks one deterministic order of
  events, not every possible one, and it is not a load test.
- Anything about deadlocks. The lock order (copy, then member) is argued in
  `BorrowBook`, not tested.
- Behaviour on other PostgreSQL versions or on Supabase's connection pooler.
  Transaction-mode poolers (such as Supavisor on port 6543) can change how
  sessions and locks behave; the test talks to Postgres directly.
- Anything about the lock if the code is run on SQLite, where the locks do
  nothing at all.

### What the return lock tests prove, and what they do not

`tests/Concurrency/ReturnLockContentionTest.php` uses the same two-connection
method, with `return-worker.php` as the second connection.

**It proves:** two simultaneous returns of the same loan make the second wait
on the copy lock, and it is then refused, with **only one fine** existing
afterwards — so the unique index on `fines.loan_id` is a second line of defence
rather than the only one. It also proves that **two copies of one book returned
at the same moment promote two different members**, not the same member twice:
the conditional claim in `PromoteNextReservation` means the losing return moves
on to the next member in line.

That second test is the one that matters most. Promotion is the only place in
the application where a stranger is given something, and getting it wrong
either strands a copy or hands one member two copies while the next waits.

**It does not prove:**

- Anything about a return racing a cancellation or an expiry. All three free a
  copy through the same action and take the same lock, but only
  return-versus-return and return-versus-reserve are actually raced.
- That no other interleaving is wrong, for the same reasons as everywhere else
  on this page.

### What the renewal lock tests prove, and what they do not

`tests/Concurrency/RenewLockContentionTest.php` uses the same two-connection
method, with `renew-worker.php` as the second connection. It checks that a renewal
blocks on the copy's row lock and then decides on what the first transaction
committed, in three situations: a second renewal of the same loan, a return of the
same loan, and a reservation of the same book.

**It proves:** `RenewLoan` takes the copy lock before it checks anything, so a
renewal that overlaps one of those waits for it and then sees the committed
result, and the loan is extended at most once.

**It now proves the renewal/reservation race end to end, with both sides real.**
The reserving side is `App\Actions\ReserveBook`, running in the test's own open
transaction; the renewing side is `App\Actions\RenewLoan`, running in a separate
process on its own connection. Neither is played by hand. A second test runs the
two in the opposite order (renewal first, reservation after) and checks the
result is consistent that way round too: exactly one of the pair succeeds,
never both and never neither.

The last test is still a **control**, and is deliberately not a test of
`ReserveBook`: it writes a reservation by hand _without_ the copy lock and shows
that the renewal then goes straight through, so both succeed. It exists to make
the dependency visible — it is what the first test would look like if the lock
were ever removed from `ReserveBook`.

### What the reservation lock tests prove, and what they do not

`tests/Concurrency/ReserveLockContentionTest.php` does the same for the
reserving side, with `reserve-worker.php` as the second connection: a
reservation arriving while the only copy is being returned, two members
reserving one book at once, and one member reserving the same book twice at
once.

**It proves:** `ReserveBook` locks the book's copies before it checks anything,
so a reservation that overlaps a return or another reservation waits and then
decides on the committed result. Two members get distinct queue places; one
member gets one reservation.

**It does not prove:**

- Anything about a hold expiring against a concurrent reservation.
  `ExpireHold` exists now and takes the same copy lock, but no contention test
  drives it against `ReserveBook`.
- That no other interleaving is wrong, for the same reasons as the borrowing
  tests above: one deterministic order of events each, not a load test.

### What the notification claim tests prove, and what they do not

`tests/Concurrency/NotifyClaimContentionTest.php` uses the same two-connection
method, with `notify-worker.php` as the second connection. It races two
workers at the **same promotion** — the situation a redelivered queue job
creates — and checks what each one sends.

**It proves:** the conditional `UPDATE` in `NotifyMemberOfReadyHold`
(`set notified_at = now() where id = ? and notified_at is null`) is arbitrated
by PostgreSQL, not by luck. The second worker is observed blocked on that
exact statement in `pg_stat_activity`, and once the first commits, the second
finds the claim taken and sends nothing. Exactly one `notifications` row
exists afterwards. The third test does the same against a claim that was
released after a failed send, so the release and the race are shown to work
together rather than only apart.

**It does not prove:**

- That a worker killed outright is handled. It is not: `failed()` is code in
  the worker, so a `SIGKILL` between the claim and the queued job strands the
  claim. That is a recorded gap, not a covered case.
- Anything about the scheduled commands' claims
  (`due_reminder_sent_at`, `overdue_notice_sent_at`). They use the same
  one-statement pattern and the same argument applies, but only the hold
  notification is actually raced here.
- That no other interleaving is wrong, for the same reasons as above.

### Checking by hand

To watch the same wait in two `psql` sessions against the test database
(`docker exec -it library-test-pg psql -U postgres -d library_test`), after
creating a copy row:

```sql
-- session 1
BEGIN;
SELECT * FROM book_copies WHERE id = 1 FOR UPDATE;
-- leave it open

-- session 2: this blocks until session 1 ends
BEGIN;
SELECT * FROM book_copies WHERE id = 1 FOR UPDATE;

-- session 1
UPDATE book_copies SET status = 'on_loan' WHERE id = 1;
COMMIT;
-- session 2 now returns the row with status = on_loan
```

## Continuous integration

`.github/workflows/tests.yml` runs on every push to `main` and `develop`, on
every pull request, and on a weekly schedule. A run against a pull request that
is already superseded is cancelled, so the newest commit is the one that counts.

### What CI runs

The `checks` job runs each check as a separate step, so a red build names the
check that broke rather than reporting one opaque failure for any of five
causes. The steps run in this order, and the first failure stops the job:

| Step                | Command                                        | Catches                                  |
| ------------------- | ---------------------------------------------- | ---------------------------------------- |
| Lint and format     | `npm run check`                                | formatting in JS, Vue, Markdown, GraphQL |
| Type check frontend | `npm run types:check`                          | TypeScript and Vue template type errors  |
| Code style          | `vendor/bin/pint --test --parallel`            | PHP style                                |
| Static analysis     | `vendor/bin/phpstan analyse --memory-limit=2G` | PHP type errors, at level 7              |
| Tests               | `php artisan test`                             | Unit, Feature **and** Concurrency        |

The `mutation` job runs separately, on pull requests and on the weekly
schedule only, because it is slow. See [Mutation testing](#mutation-testing).

The job itself has a 20 minute timeout (45 for mutation). A step that hangs is
killed and the build goes red; it is never reported as a pass.

### The Concurrency suite in CI

The Concurrency tests do run in CI. They start a second PHP process per test
(`tests/Concurrency/*-worker.php`) which opens its own connection and races the
test for a row lock. Both processes reach the Postgres service container on
`127.0.0.1:5433`, the same host and port `phpunit.xml` uses locally, and each
worker is handed the database settings explicitly by the test that starts it.
Nothing about them depends on a developer machine, so they are not excluded and
must not be: they are the only tests that prove the locking rules hold.

### Why PHPStan gets a raised memory limit

PHPStan exits **255** when it exhausts its memory limit, with a PHP fatal error
rather than a list of findings. That is a non-zero exit, so the step fails and
the build goes red — a crash is never reported as success. The limit is raised
to 2G (and the process `memory_limit` set to `-1`) so that a normal run has
room, rather than to hide a crash. It is deliberately not unlimited at the
PHPStan level; a runaway analysis is still bounded by the job timeout.

### How to read a failed build

1. Open the run and find the **first** red step. Later steps did not run.
2. The step name is the check. Reproduce that one check locally (below)
   rather than the whole suite.
3. For a test failure, the output names the test file and the assertion. Run
   that file alone locally.
4. For PHPStan, a `Fatal error: Allowed memory size ... exhausted` means the
   analysis crashed rather than found an error — raise `--memory-limit`, do
   not add a baseline entry.

### What was verified, and how

The workflow was not trusted until it had been seen to fail. On the
`ci-failure-proof` branch, each category of breakage was pushed on its own and
the run observed:

| Breakage                                                | Step that went red            | Run         |
| ------------------------------------------------------- | ----------------------------- | ----------- |
| Business rule: `max_active_loans` 3 → 99                | Tests (full suite)            | 47044091908 |
| Style: a badly formatted `app/Actions/CiStyleProbe.php` | Code style (Pint)             | 47044492233 |
| Type: a string assigned to a `number` in `my/Loans.vue` | Type check frontend (vue-tsc) | 47045203466 |

In each case the steps after the failure did not run, and the step name
identified the check. The business-rule probe also failed
`Tests\Concurrency\BorrowLockContentionTest`, which is direct evidence that the
two-process lock tests really execute on CI rather than being skipped.

The branch is kept, not deleted, so those red runs can still be inspected.

### Running each check locally

Reproduce any failure before pushing. These are the same commands CI runs:

```bash
npm run check          # formatting; `npm run check:fix` fixes it
npm run types:check    # vue-tsc
vendor/bin/pint --test # PHP style; `vendor/bin/pint` fixes it
vendor/bin/phpstan analyse --memory-limit=2G
php artisan test       # the full suite, including Concurrency
```

Everything at once, as a single gate:

```bash
composer ci:check
```

The test database must be running first; see
[Start the test database](#start-the-test-database). `composer ci:check` is a
convenience for local use — CI runs the checks as separate steps so it can tell
you which one failed.

### Mutation testing

Mutation testing changes the code in small ways and checks that some test
notices. A surviving mutant is a line the suite executes but does not actually
assert anything about.

It needs a coverage driver, which is not installed locally. CI installs
**PCOV** as a PHP extension in the `mutation` job, so `composer.json` is
untouched and local runs are unaffected. To run it on your own machine you
would need PCOV or Xdebug installed in your PHP.

The job scores mutations of `App\Actions` — where the business rules live —
against the Unit and Feature suites. The Concurrency suite is excluded from the
scoring run because those tests wait on real lock contention between processes,
which does not survive mutation testing's parallel execution.

The score at the time of writing is **73.44%**, and the build fails if it drops
below 68. It was 68.75% before the survivors described below were closed.

**Pest's `--min` is deliberately not used.** With `--parallel`, Pest reported a
score of 68.75% against `--min=70` and still exited 0 — the threshold did not
fail the build. The job therefore reads the score from Pest's own output and
checks it in an explicit step, which also fails when no score is found at all,
so a crashed run cannot be mistaken for a pass.

#### Survivors that were real, and the tests that killed them

Each was confirmed by applying the mutant, watching the new test fail, and
watching it pass again on unchanged code.

- **`PromoteNextReservation`, `$claimed > 0`.** A promotion is believed only
  when the claiming UPDATE actually changed a row. Mutating this to `>= 0` or
  `> -1` makes every claim look successful, so a member taken by a competing
  promotion is reported as promoted while the next member in line is skipped.
  The Concurrency suite caught this; the Feature suite did not, and CI scores
  against Unit and Feature. Killed by _a reservation claimed by somebody else
  between the read and the update is skipped_, which stages the race in one
  process with a `Reservation::retrieved` hook.
- **`PromoteNextReservation`, `$alreadyTried = 0`.** The loop's starting mark
  must sit below every real id. Mutated to `1` it skips reservation id 1. The
  suite never sees id 1, because tables are not reset between tests, so the
  mutant was invisible — but on a freshly migrated database it would shelve a
  copy over the head of the only member queueing. Killed by _the member waiting
  on the very first reservation row is promoted, not skipped_, which creates
  that row with an explicit id.
- **`ExpireHold` and `CancelReservation`, the pre-locked copy guard.** The copy
  is locked from the caller's model before the reservation is re-read, so a
  reservation promoted in between arrives with nothing pre-locked. That path
  had no test at all, and `&&` to `||` crashes on null once it does. Killed by
  the two _promoted between being loaded and being locked_ tests.

#### Survivors left as equivalent

These cannot change behaviour, so no test can kill them without asserting on
the implementation rather than on a library rule:

| Survivor                                                           | Why it is equivalent                                                                                                                |
| ------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------- |
| `RemoveIntegerCast` on `hold_days`, `renewal_days`, `max_renewals` | every one of these config values is already an `int`, so the cast is a defensive no-op                                              |
| `$alreadyTried = 0` → `-1`                                         | ids are always positive, so `id > -1` and `id > 0` select the same rows                                                             |
| `IdenticalToNotIdentical` on the pre-locked copy comparison        | both branches yield the row with that key — one reuses the locked instance, the other re-queries it                                 |
| `RemoveMethodCall` on `setRelation('bookCopy', …)` in `RenewLoan`  | pre-seeding the relation only avoids a query; lazy loading fetches the same copy                                                    |
| `lockHeldCopy`'s null guard and early returns                      | the pre-lock is a lock-_ordering_ step to reduce deadlocks, not a correctness one; inverting it survives even the Concurrency suite |

The last of these is the one to revisit if deadlocks ever appear in production:
it is unobservable in outcome, but it is not pointless.

#### Mutation by hand, outside `App\Actions`

The CI job scores `--class='App\Actions'`, so **configuration and wiring are
never mutated by it** — `routes/console.php`, `AppServiceProvider` and the
like. A test over those files can be as hollow as any other and the score will
not say so.

Where such a test is added, the mutants are applied by hand and recorded here.
The method is the one in
[Checking by hand](#checking-by-hand): apply the mutant, watch the new test go
red, restore, watch it go green.

**`routes/console.php`** — [`ScheduleRegistrationTest`](../tests/Feature/ScheduleRegistrationTest.php),
10 mutants, all killed:

| Mutant                                                     | Killed by                       |
| ---------------------------------------------------------- | ------------------------------- |
| `timezone(config('library.timezone'))` → `timezone('UTC')` | 4 tests                         |
| the `timezone()` call dropped entirely                     | 4 tests                         |
| `dailyAt('00:30')` → `dailyAt('08:00')`                    | 3 tests                         |
| `dailyAt('09:00')` → `dailyAt('17:00')`                    | 3 tests                         |
| overdue notices moved onto the reminders' time             | 3 tests                         |
| `withoutOverlapping(30)` dropped                           | 1 test                          |
| `withoutOverlapping(30)` → `withoutOverlapping()`          | 1 test                          |
| the whole `expire-holds` entry deleted                     | 5 tests                         |
| `config('library.timezone')` → `config('app.timezone')`    | 4 tests                         |
| a stray fourth registration added                          | 5 tests                         |

The first two are the ones that motivated the test. **An expression alone does
not pin a time** — `30 0 * * *` is half past midnight in whatever zone the
event carries — so the test asserts the resolved UTC instant as well as the
expression and the timezone separately. That is the assertion no single
mutation satisfies on its own.

**`AppServiceProvider`'s row-locking guard** —
[`RowLockingGuardTest`](../tests/Feature/RowLockingGuardTest.php), 4 mutants,
all killed: the production `throw` downgraded to a warning, `sqlite` added to
the allowed-driver list, the non-production warning dropped, and the guard made
to throw in every environment rather than only production. See
[decision 017](decisions/017-refuse-to-boot-without-row-locking.md).

## Things this project learned the hard way

Each of these is a lesson paid for with a real bug in this codebase. They are
recorded with the example, because the lesson without the example is a slogan.

### 1. A test that still passes when its rule is deleted proves nothing

**Verify a test by breaking the thing it tests.** If the test does not go red,
it was never testing that thing.

**The example: the N+1 test that `whenLoaded` made vacuous.** A test asserted
that loading a page issued a bounded number of queries, to catch N+1s. It
passed. It would have passed with the eager loading removed entirely — because
the resource used `whenLoaded()`, which silently omits a relation that was not
loaded rather than lazily fetching it. With the eager load gone, the relation
was simply absent from the response, so no extra queries were issued and the
count assertion held. **The test was measuring a page that no longer contained
the data.**

The fix was to assert the data is present _and_ the query count is bounded. The
habit is the general form: after writing a test, delete the rule and watch it
fail. The mutation testing job
([below](#mutation-testing)) automates exactly this, which is why it exists.

### 2. Assert the scenario is real before asserting the outcome

A test has two halves: _this situation holds_, and _therefore this result_.
Almost all of the effort goes into the second half, and almost all of the
silent failures are in the first.

**Three examples from this codebase:**

- **The timezone helper that dropped the offset.** A fine test constructed "7am
  Tuesday in Manila" through a helper that lost the timezone, so the moment it
  actually built was a different one. The assertion about the fine passed
  against a rule that was wrong, because the scenario was never the scenario.
  Tests now assert the constructed moment is what was intended before
  asserting what it costs.
- **`dragons` / `dragon`.** A catalogue search test searched for one term and
  seeded another — close enough to read as identical. The search returned
  nothing, the test asserted "no unexpected results", and it passed.
  A test that asserts an absence must first prove the thing could have been
  present.
- **The fine cap that made a wrong formula right.** The per-book replacement
  cost was first implemented as `min(bookPrice, configDefault)` — treating the
  config value as a ceiling over the book's own price, which is backwards
  ([decision 010](decisions/010-fine-capped-at-the-books-replacement-cost.md)).
  The test passed, because the fixture's book was priced _below_ the default,
  so both the right and the wrong formula gave the same number. The test now
  covers a book priced **above** and one **below** the default, which is the
  only arrangement that can tell the two formulas apart.

The habit: **ask what the test would do if the code were wrong in the most
plausible way**, and make sure the fixture can tell the difference.

### 3. A check that cannot fail is not a check

A passing build is only evidence if failing was possible.

**Two examples, both in CI:**

- **PHPStan crashing on its memory limit.** PHPStan exits **255** when it
  exhausts memory, with a PHP fatal error instead of a list of findings. That
  is a non-zero exit, so the step does go red — but the failure reads as an
  analysis failure, and the temptation is to add a baseline entry rather than
  raise the limit. A crash is not a clean run, and it is not a finding either;
  it is **no information at all**. The limit is now raised to 2G deliberately
  (and not to unlimited, so a runaway analysis is still bounded by the job
  timeout).
- **Pest's `--min` exiting 0 below its own floor.** With `--parallel`, Pest
  reported a mutation score of 68.75% against `--min=70` and **still exited
  0**. The threshold did not fail the build. The job now reads the score from
  Pest's output and checks it in an explicit step — one that **also fails when
  no score is found at all**, so a crashed run cannot be mistaken for a pass.

The habit, and it is the same one as lesson 1: **prove the check can go red.**
The whole `ci-failure-proof` branch exists for this — each category of breakage
was pushed on its own and the red run observed and recorded
([above](#what-was-verified-and-how)). The branch is kept, not deleted, so
those runs can still be inspected.

### 4. The mutation score does not mean what it looks like

**Mutations are scored against Unit and Feature only.** The Concurrency suite
is excluded from the scoring run, because those tests wait on real lock
contention between processes and that does not survive mutation testing's
parallel execution.

So a surviving mutant may be **a scoping artifact rather than a gap**: the
behaviour is tested, just not by a suite that counts. `PromoteNextReservation`'s
`$claimed > 0` was exactly this — the Concurrency suite caught it, the Feature
suite did not, and it showed up as a survivor. The fix was to stage the race
inside one process with a `Reservation::retrieved` hook so a Feature test could
kill it too.

Read a survivor as a question, not a verdict. The three categories are: a real
gap, an equivalent mutant that cannot change behaviour, and this one.

### 5. Ids start above 1, so first-row bugs are invisible by construction

Tables are **not reset between tests** — `RefreshDatabase` rolls back inside a
transaction and sequences keep climbing — so no test ever sees a row with
id 1 unless it creates one explicitly.

**The example: `$alreadyTried = 0` in `PromoteNextReservation`.** The loop's
starting mark must sit below every real id. Mutated to `1`, it skips
reservation **id 1**. The entire suite passed, because the suite never sees
id 1. On a freshly migrated database — a brand-new library, the first member to
ever reserve anything — it would shelve a copy over the head of the only member
queueing.

It is now killed by _the member waiting on the very first reservation row is
promoted, not skipped_, which creates that row with an explicit id.

The habit: **anything that compares against an id boundary needs a test that
constructs the boundary**, because the environment will never hand it to you.

### 6. What the concurrency tests prove, and what they do not

Stated plainly, because it is easy to over-read a green Concurrency suite:

**They prove:** the `lockForUpdate()` calls are really taken; a second
transaction really blocks on them (observed in `pg_stat_activity`, not
inferred from timing); and the waiter then decides on what the first
transaction committed. Delete a lock and a specific named test fails.

**They do not prove:**

- **That no other interleaving is wrong.** Each test checks **one
  deterministic order of events**.
- **Anything about deadlocks.** Lock ordering is argued in docblocks, never
  exercised.
- **Anything under load.** These are not load tests. Two processes, once.
- **Anything about the connection pooler.** They talk to PostgreSQL directly;
  Supabase's pooler is never in the path
  ([decision 003](decisions/003-postgresql-on-supabase-session-pooler.md)).
- **Anything on SQLite**, where the locks do nothing at all.

The control test in `RenewLockContentionTest` is the honest expression of this:
it writes a reservation by hand _without_ the copy lock and shows both
operations then succeed. It exists so the dependency is visible — it is what
the real test would look like if the lock were ever removed from `ReserveBook`.

## Things the suite deliberately cannot catch

- It never runs against Supabase, so anything specific to Supabase (the
  connection pooler, extensions, row-level security) is untested.
- Migrations run only forwards. A `down()` is never executed.
