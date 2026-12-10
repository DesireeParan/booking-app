# Known gaps

Everything open, in one list. Each entry says **what it is**, **what could go
wrong**, and **when it should be addressed**.

Nothing here is a surprise or a bug report — these are things that were decided
against, deferred, or never built, recorded so that nobody has to rediscover
them. Where a gap has a decision behind it, the decision is linked.

**Nothing in this file is covered by a test unless it says so.** If an entry
describes a risk, assume the suite would not catch it.

---

## Correctness and data integrity

### The claim-then-die window

**What it is.** Every message that must not be sent twice marks its row as
notified _before_ handing the notification to the queue
([016](decisions/016-claim-then-send-with-release-on-failure.md)). A send that
fails normally hands that claim back. A process **killed outright** — `SIGKILL`,
an OOM kill, a power cut, an evicted container — between the claiming `UPDATE`
and the job insert runs neither the send nor the release.

**What could go wrong.** The row says notified, no job exists, and that member
is never told. For `ReservationReadyNotification` this is the worst failure in
the system: `expires_at` is already running, so the hold lapses uncollected and
the member is **not re-queued** — they lose the copy _and_ their place in line,
with no warning. **Nothing currently detects this.**

The window is one `UPDATE` plus one job insert. Small, but not zero.

**When.** Before this handles real members' holds. The two honest fixes:

- **A reconciliation pass** — a scheduled command finding rows claimed more
  than a few minutes ago with no matching `notifications` row and no job on the
  queue, re-arming them. The real fix; not expensive, but it needs a reliable
  way to ask "is there still a job for this", which the database queue driver
  can answer and others cannot.
- **Transactional enqueueing** — claim and enqueue in one transaction, so a
  kill rolls back both. Possible only while the queue lives in the same
  database, as it does today (`QUEUE_CONNECTION=database`), and it ties the
  queue driver to a business rule.

### `.env.example` is fixed; the file itself is still untested

**Closed, with one piece left open.** `.env.example` now ships
`DB_CONNECTION=pgsql` in the Supabase session-pooler shape, and the
application refuses to boot in production on a driver that discards row locks
([017](decisions/017-refuse-to-boot-without-row-locking.md)). The near-miss —
what it was, why it was wrong, what it would have cost — is recorded there.

**What remains.** **Nothing asserts the contents of `.env.example`,** and this
suite cannot. `phpunit.xml` sets `DB_CONNECTION=pgsql` for every run and
`tests/TestCase.php` refuses any database not ending in `_test`. Both are
deliberate and both must stay, so the suite is structurally unable to observe
what a fresh clone would copy. Change `.env.example` back to SQLite tomorrow
and all 560 tests still pass.

The boot guard is the mitigation rather than the test: it catches a bad
`DB_CONNECTION` wherever it came from, which is the larger set. A real test
would have to parse `.env.example` and assert on it — cheap to write, but it
asserts a string in a file rather than a behaviour, and it would not catch a
connection set from a deploy panel. Worth adding if `.env.example` is ever
edited casually; not worth it as the only guard, which is why the guard
exists.

**When.** Optional. The expensive half is closed.

### The schedule registration — closed, except the mutex's behaviour

**Closed.** [`ScheduleRegistrationTest`](../tests/Feature/ScheduleRegistrationTest.php)
(12 tests) now asserts the registration in `routes/console.php`: for each of
the three commands the cron expression, the timezone, `withoutOverlapping` and
its expiry, plus the real UTC instant expression and timezone produce together
— which is the assertion no single mutation can satisfy on its own. It also
pins the set of registered commands, their order within a library day, and
that the timezone is read from `config('library.timezone')` rather than
hardcoded or taken from `app.timezone`.

Verified by mutation: ten mutants were applied to `routes/console.php` and all
ten turned the suite red, including the three named when this gap was written
(00:30 Manila → 00:30 UTC, dropping the `timezone()` call, shifting a time).

**`withoutOverlapping()` turned out to be assertable** — this entry previously
assumed it was not. `Event::$withoutOverlapping` and `Event::$expiresAt` are
public properties, so both are checked, and dropping the call or changing its
expiry is caught.

**What remains unverifiable here.** Three things, precisely:

- **That the mutex actually prevents a second run.** The tests assert the
  event is _configured_ with `withoutOverlapping(30)`, not that the mutex
  works. Proving that needs two concurrent scheduler processes contending for
  a cache lock, which is a concurrency test against a cache driver, not a
  schedule test. Laravel's own suite covers the mechanism; what is unproven is
  only this application's use of it under real contention.
- **That the scheduler is actually running in the deployed environment.** No
  test can see whether `php artisan schedule:run` is wired into cron or a
  container's supervisor. If it is not, every assertion here still passes and
  no hold ever expires. This is a deployment concern and the single most
  consequential untested thing about the schedule.
- **That `expiresAt(30)` is long enough.** 30 minutes is a judgement about how
  long a plausible run takes, not a measured figure. A run that legitimately
  exceeded it could be started on top of itself; all three commands are safe
  to run twice, so this is about duplicated work rather than correctness.

**When.** The first two matter before this serves real members; the deployment
one belongs with whatever runbook covers the queue worker, since it has the
same failure shape — a process nobody notices has stopped.

### Nothing is tested against the connection pooler

**What it is.** The concurrency tests talk to PostgreSQL directly. Production
goes through Supabase's **session pooler**
([003](decisions/003-postgresql-on-supabase-session-pooler.md)).

**What could go wrong.** Session-mode pooling should preserve lock and
transaction behaviour, which is exactly why it was chosen over transaction
mode — but that is an argument, not a test. If the connection were ever moved
to the **transaction pooler** (Supavisor, port 6543), locks held across a
transaction are precisely what that mode is entitled to disturb, and every
guarantee in [process/](process/) would need re-examining.

**When.** Before any change to the connection mode. Not worth building a
pooler into CI otherwise.

---

## Untested paths

### Hold expiry is never raced against anything

**What it is.** `ExpireHold` takes the same copy lock as borrowing, reserving,
returning and cancelling, so the ordering argument is the same one that holds
everywhere else. But **no two-connection contention test drives it.** The
single-process load-then-lock race _is_ covered.

**What could go wrong.** The docblock claims a member collecting their hold at
the exact moment the scheduler runs either gets the book or does not, never
both. That claim is unproven across real processes. This is the largest
remaining hole in the lock testing.

**When.** Whenever the concurrency suite is next extended. The pattern is
already established by the four existing `*-worker.php` files.

### Deadlocks are argued, never tested

**What it is.** Lock ordering — copy, then member; copies ordered by id — is
reasoned about carefully in docblocks and never exercised. One mutation
survivor is `lockHeldCopy`'s null guard, which survives **even the Concurrency
suite** because the pre-lock is a lock-_ordering_ step rather than a
correctness one.

**What could go wrong.** A future action taking the same rows in a different
order could deadlock under load, and nothing would catch it before production.

**When.** If deadlocks ever appear. That mutation survivor is the first thing
to revisit; it is unobservable in outcome but it is not pointless.

### Single interleavings only

**What it is.** Every concurrency test checks **one deterministic order of
events**. They are not load tests.

**What could go wrong.** An interleaving nobody thought to stage. The tests
prove the locks are taken and honoured, not that every possible ordering is
correct.

**When.** Not a planned piece of work; recorded so nobody overstates what the
suite proves.

### Migrations only run forwards

**What it is.** A `down()` method is never executed by anything.

**What could go wrong.** A rollback in production would be the first time any
`down()` ran.

**When.** Before anyone relies on rolling back a migration.

---

## Missing interface

### No admin UI for `replacement_cost`

**What it is.** The `/admin/books` routes and pages were never built, so there
is **nowhere in the application** to set `books.replacement_cost`.

**What could go wrong.** The per-book fine cap
([010](decisions/010-fine-capped-at-the-books-replacement-cost.md)) is mostly
theoretical: the column can only be populated by a seeder or in tinker, so in
practice nearly every book falls back to `default_replacement_cost` (500). An
expensive book that is never returned costs the library more than it can
charge; a cheap one is capped well above its value.

**When.** Phase 6 (UI), alongside the rest of the admin screens.

### No in-app notifications page

**What it is.** Every notification is written to the `notifications` table as
well as emailed — the data is all there — but nothing renders it.

**What could go wrong.** A member who misses the email has only
`/my/reservations` to find out their book is ready. Since the stored payload
holds the **parts** (title, barcode, dates) rather than a rendered sentence,
building the page later is a rendering job and not a migration.

**When.** Phase 6. The channel was added early precisely so the data would
exist when the page was built.

### No desk screen for staff renewal

**What it is.** `POST /desk/loans/{loan}/renew` works and is tested; there is
no Vue page that posts to it. There is also **no GraphQL mutation** for staff
to renew on a member's behalf, by design — the desk route is the only way.

**What could go wrong.** Nothing silently; the capability simply is not
reachable from the UI.

**When.** Phase 6.

_(Note: [business-rules.md](business-rules.md) previously described this as "no
staff renewal over GraphQL, no desk page for it", which overstates it — the
route exists and works.)_

### Due dates are not yet rendered on the library clock

**Closed for the member pages.** `useTranslations` renders every date through
`formatDate` / `formatDateTime`, both pinned to `Asia/Manila`, and
`calendarDaysUntil` counts "due in N days" by comparing **calendar dates read
on the library clock** — the same rule `Loan::isOverdue()` applies
([008](decisions/008-calendar-days-on-the-library-clock.md)). So a loan due
7am Tuesday Manila reads as overdue from Tuesday on the page and on the
server alike, rather than as Monday.

**Still to watch.** The desk screens render no dates at all yet, so there is
nothing wrong there today — but the rule is not enforced by a test, only by
the helpers being the convenient option. Any date added to the UI from here
should go through `formatDate` / `formatDateTime` rather than a bare `Date`,
whose output follows the reader's own clock.

**When.** As each remaining screen starts showing dates.

---

## Product decisions left open

### Reserving is refused when a copy is available

**What it is.** `ReserveBook` refuses with `CopyAvailableToBorrow` when a copy
is on the shelf, telling the member to borrow it instead
([014](decisions/014-reserving-refused-when-a-copy-is-available.md)).

**What could go wrong.** Nothing stops another member borrowing that copy
first — correct in itself, but it means a member told "borrow it instead" may
travel to the library and find it gone, with no option but to join the queue
they tried to join earlier. Remote browsers feel this most.

**When.** Whenever the reservation UX is designed. Whether a "queue anyway"
option is right is a product decision, and it needs an answer to what such a
reservation _means_ — does it hold the copy, or queue behind it?

### A failed due-soon reminder is never retried

**What it is.** Unlike the other two messages, this claim is deliberately not
released
([015](decisions/015-repeated-overdue-notices-single-due-soon-reminder.md)).

**What could go wrong.** A member whose reminder lands in `failed_jobs` simply
does not get one, unless an operator retries it by hand. The reasoning is that
nothing runs down against them and the next daily run would no longer match the
loan anyway.

**When.** Only if the window is widened to include loans due today — which is
exactly what `reminder_days_before` exists to avoid. Probably never.

### Nothing reminds a member a second time before a due date

**What it is.** One reminder per loan, and **a renewal does not re-arm it**
([011](decisions/011-extension-counted-from-the-current-due-date.md)).

**What could go wrong.** A member who renews on the strength of the reminder
and then forgets again hears nothing until the book is overdue and money is
accruing.

**When.** A product decision. The test _a renewal does not re-arm the due-soon
reminder_ exists so that changing it is deliberate.

### Overdue notices never stop and never escalate

**What it is.** A loan never returned is notified every three days
indefinitely — even after the fine hits the replacement-cost cap and stops
growing, at which point the notice repeats the same number forever.

**What could go wrong.** A real library escalates: a final notice, then a bill
for the replacement, then the account is suspended. None of that machinery
exists, so the system's only response to a book that is gone for good is to
email about it fortnightly, forever.

**When.** Whenever lost-copy handling is built — which is also the missing
action behind `CopyCannotBeReturned` and the reason a never-returned loan never
gets a fine row.

### Unreviewed Filipino wording

**What it is.** Every member-facing string exists in both `lang/en.json` and
`lang/fil.json`, and the tests assert the Filipino strings are _used_ — the
right language reaching the right person is well covered. **Nobody has reviewed
whether the Filipino reads well.**

**What could go wrong.** A refusal or a notice that is grammatically awkward,
unidiomatic, or unintentionally brusque to a native speaker. The tests cannot
catch this; they check which string was chosen, not whether it is good.

**When.** Before this is used by real members. It needs a native speaker, not a
developer.

### No DST handling

**What it is.** `startOfLibraryDay()` and `dayOnLibraryClock()` convert through
`config('library.timezone')`. **Asia/Manila does not observe daylight saving**,
so the conversion is never exercised across a transition.

**What could go wrong.** Nothing today. If the library clock were ever moved to
a zone that observes DST, the day boundary would shift by an hour twice a year
and the behaviour on those two days is unknown and untested — affecting fines,
overdue status, hold expiry and the due-soon window simultaneously.

**When.** Before `library.timezone` is ever changed to a DST-observing zone.

---

## Performance

### `can_renew` costs up to 2 queries per loan

**What it is.** Every loan on `/my/loans` asks `RenewLoan::refusalFor()`, which
may query for a competing reservation and for an unpaid fine. A page of 10
loans can add up to **20 queries** beyond the ones that load the page.

**What could go wrong.** Nothing at this library's size. It does not scale with
page size, and it is correct — the flag asks the real rule rather than carrying
a copy of it, which is the property worth keeping
([007](decisions/007-rules-in-action-classes.md)).

**When.** Phase 7 (performance). Work the two checks out for the whole page at
once, or carry them on the query that loads the loans — without moving the rule
out of the action.

### The fine is recalculated per overdue notification

**What it is.** Each notice calls `CalculateLateFine`, which is correct and
cheap for one loan. A batch of a thousand overdue loans is a thousand calls
plus the eager-loaded book behind each.

**What could go wrong.** Not a problem at this size; would be at ten times it.

**When.** Phase 7, with the `can_renew` work.

---

## Documentation that disagreed with the code

Found during this documentation pass. The first three are **corrected**; the
rest are recorded above as code-side issues.

| What the docs said                                                  | What the code does                                                                                                                                                                                                                                                                      | Status               |
| ------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------- |
| Promotion sets `notified_at` (business-rules.md in three places)    | `PromoteNextReservation` explicitly does **not** write it; `NotifyMemberOfReadyHold` claims it at send time. The same file described this correctly elsewhere, so it contradicted itself. Stale text from the [016](decisions/016-claim-then-send-with-release-on-failure.md) reversal. | **Corrected**        |
| `ReserveBook` locks only the book's copies                          | It also locks the **member** row, to stop one member reserving two different books past the limit at once. Reasoning existed only in a code comment.                                                                                                                                    | **Corrected**        |
| testing.md lists Borrow, Renew, Reserve and Notify contention tests | [`ReturnLockContentionTest`](../tests/Concurrency/ReturnLockContentionTest.php) also exists (3 tests, including _two copies returned at once promote two different members_) and was documented nowhere.                                                                                | **Corrected**        |
| README and testing.md: "It runs on PostgreSQL"                      | `.env.example` shipped `DB_CONNECTION=sqlite`. Now fixed, with a boot guard behind it ([017](decisions/017-refuse-to-boot-without-row-locking.md)).                                                                                                                                     | **Closed**           |
| "No staff renewal over GraphQL, no desk page for it"                | The desk route exists and is tested; only the page is missing.                                                                                                                                                                                                                          | **Open** — see above |
