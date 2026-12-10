# Decisions

Every significant decision made during Phases 0–4, each as **context /
decision / why / consequences**. They are written down because the reasoning
was the expensive part: the code shows _what_ was chosen, never what was
rejected or what it cost.

**The reversals are the useful entries.** Where a decision was changed, both
the original and the reason it changed are recorded in the same file. Those are
the ones that will stop the same mistake being made twice.

**Near-misses are recorded too**, marked as such: a decision taken because
something was found to be wrong before it caused harm. They say what it was,
why it was wrong, and what it would have cost. [017](017-refuse-to-boot-without-row-locking.md)
is one.

## The record

### Shape of the project

| #                                                  | Decision                               | Reversed? |
| -------------------------------------------------- | -------------------------------------- | --------- |
| [001](001-library-app-over-appointment-booking.md) | A library app, not appointment booking | —         |
| [002](002-backend-first-phase-order.md)            | Backend first, UI afterwards           | —         |

### Infrastructure

| #                                                   | Decision                                                                       | Reversed?                                    |
| --------------------------------------------------- | ------------------------------------------------------------------------------ | -------------------------------------------- |
| [003](003-postgresql-on-supabase-session-pooler.md) | PostgreSQL, Supabase as database only, session pooler                          | **yes** — direct connection → session pooler |
| [004](004-tests-on-real-postgres.md)                | Tests on real PostgreSQL, not SQLite                                           | **yes** — SQLite → PostgreSQL                |
| [017](017-refuse-to-boot-without-row-locking.md)    | `.env.example` ships Postgres; production refuses a driver without row locking | — _(near-miss)_                              |

### Authentication and the two doors

| #                                                  | Decision                                                                | Reversed? |
| -------------------------------------------------- | ----------------------------------------------------------------------- | --------- |
| [005](005-vue-starter-kit-fortify-session-auth.md) | Vue starter kit with Inertia; Fortify session auth, not JWT; not Breeze | —         |
| [006](006-sanctum-tokens-for-graphql.md)           | Sanctum tokens for GraphQL, not session middleware                      | —         |

### Where the rules live

| #                                     | Decision                                      | Reversed?                                       |
| ------------------------------------- | --------------------------------------------- | ----------------------------------------------- |
| [007](007-rules-in-action-classes.md) | Rules in Action classes, called by both doors | **yes** — rules at the doors → rules in actions |

### Time and money

| #                                                         | Decision                                                        | Reversed?                                   |
| --------------------------------------------------------- | --------------------------------------------------------------- | ------------------------------------------- |
| [008](008-calendar-days-on-the-library-clock.md)          | Calendar days on the library clock, not 24-hour blocks, not UTC | **yes** — UTC timestamps → library calendar |
| [009](009-library-timezone-separate-from-app-timezone.md) | `library.timezone` separate from `app.timezone`                 | —                                           |
| [010](010-fine-capped-at-the-books-replacement-cost.md)   | Fine capped at the book's own `replacement_cost`                | **yes** — global cap → per-book cap         |
| [011](011-extension-counted-from-the-current-due-date.md) | A renewal extends from the current due date, not from today     | —                                           |

### Circulation rules

| #                                                        | Decision                                                            | Reversed?                    |
| -------------------------------------------------------- | ------------------------------------------------------------------- | ---------------------------- |
| [012](012-staff-bypass-no-renewal-rules.md)              | Staff bypass no renewal rules — no unaudited override               | —                            |
| [013](013-holds-expire-whole-day-at-0030.md)             | Holds expire whole-day, at 00:30; expired holders are not re-queued | —                            |
| [014](014-reserving-refused-when-a-copy-is-available.md) | Reserving is refused when a copy is on the shelf                    | — _(arguable; see the file)_ |

### Notifications

| #                                                               | Decision                                                                  | Reversed?                                                                     |
| --------------------------------------------------------------- | ------------------------------------------------------------------------- | ----------------------------------------------------------------------------- |
| [015](015-repeated-overdue-notices-single-due-soon-reminder.md) | Overdue notices repeat every 3 days; the due-soon reminder is single-shot | —                                                                             |
| [016](016-claim-then-send-with-release-on-failure.md)           | Claim, then send, and release the claim on failure                        | **yes** — send-then-record was rejected, and the claim column changed meaning |

## Writing a new one

Copy the shape of any existing file: a one-line summary, then **Context**
(what was true before, with enough detail that the pressure is visible),
**Decision** (what was chosen, stated plainly), **Why** (including what was
rejected and what it would have cost), and **Consequences** (what this makes
easy, what it makes hard, and what has to stay true for it to keep working).

If you reverse one of these, do not delete it. Add a **Reversed** section to
the existing file saying what changed and what forced the change — that is the
part worth reading in a year.
