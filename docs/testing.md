# Testing

The test suite runs on **PostgreSQL**, the same engine as production, not on
SQLite. Row locks (`FOR UPDATE`), `ILIKE`, JSON operators, id type checking and
transaction behaviour all differ between the two, and a suite that passes on
SQLite says nothing about them.

The test database is separate from the application's database and is thrown
away and rebuilt freely. It is never the Supabase database.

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

| Setting | Default | Environment variable |
| --- | --- | --- |
| Host | `127.0.0.1` | `DB_HOST` |
| Port | `5433` | `DB_PORT` |
| Database | `library_test` | `DB_DATABASE` |
| User | `postgres` | `DB_USERNAME` |
| Password | `postgres` | `DB_PASSWORD` |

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

| Suite | Directory | Database handling |
| --- | --- | --- |
| Unit | `tests/Unit` | none |
| Feature | `tests/Feature` | `RefreshDatabase`: every test runs inside a transaction that is rolled back |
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
`ReserveBook`: it writes a reservation by hand *without* the copy lock and shows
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

- Anything about a hold expiring. Nothing expires holds yet (see "Known gaps"
  in `docs/business-rules.md`), so there is no code to race against.
- That no other interleaving is wrong, for the same reasons as the borrowing
  tests above: one deterministic order of events each, not a load test.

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

## Things the suite deliberately cannot catch

- It never runs against Supabase, so anything specific to Supabase (the
  connection pooler, extensions, row-level security) is untested.
- Migrations run only forwards. A `down()` is never executed.
