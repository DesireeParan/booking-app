# Library booking app

A Laravel 13 application (Inertia + Vue, Fortify, Lighthouse GraphQL) for a
library: catalogue, borrowing, reservations and fines. It runs on PostgreSQL.

Further reading in [docs/](docs/): [business rules](docs/business-rules.md) and
[testing](docs/testing.md).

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
