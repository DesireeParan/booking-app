# Library booking app

A Laravel 13 application (Inertia + Vue, Fortify, Lighthouse GraphQL) for a
library: catalogue, borrowing, reservations and fines. It runs on PostgreSQL.

**Documentation starts at [docs/README.md](docs/README.md)**, which maps every
file to the question it answers. The short version:

- [docs/architecture.md](docs/architecture.md) — how the system fits together.
- [docs/process/](docs/process/) — one file per circulation flow, step by step.
- [docs/business-rules.md](docs/business-rules.md) — the rules and the numbers.
- [docs/decisions/](docs/decisions/) — why it was built this way.
- [docs/testing.md](docs/testing.md) — running the tests and what they prove.
- [docs/known-gaps.md](docs/known-gaps.md) — what is still open.

## Running the tests

The tests run against a real PostgreSQL database, not SQLite. Start the
throwaway test database once (needs Docker):

```bash
docker run -d --name library-test-pg \
  -e POSTGRES_PASSWORD=postgres \
  -e POSTGRES_DB=library_test \
  -p 127.0.0.1:5433:5432 \
  postgres:17
```

Then:

```bash
php artisan test --compact
```

**If the tests fail with "Connection refused" on port 5433, the container is
not running.** Run `docker start library-test-pg`, or the `docker run` command
above if it does not exist yet. After a restart of your machine the container
is stopped.

The test database is separate from your application database, and the suite
refuses to run against any database whose name does not end in `_test`. Hosts,
ports and credentials can be overridden with `DB_HOST`, `DB_PORT`,
`DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`. Full details, including what
the row-lock tests do and do not prove, are in [docs/testing.md](docs/testing.md).
