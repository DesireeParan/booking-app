# Queues and mail

Everything the library sends a member — a loan receipt, "your book is ready to
collect", "your hold lapsed" — is a **queued notification**. Nothing is
delivered during the request that caused it.

Why the rules are written this way, and which event triggers which message, is
in [business-rules.md](business-rules.md#notifications). This file is about
running and debugging it locally.

## Seeing mail while you develop

The application does not talk to a real mail server in development, so nothing
you do here can email a real person.

### The default: the log driver

`.env.example` ships with:

```dotenv
MAIL_MAILER=log
```

Every email is written to `storage/logs/laravel.log` instead of being sent. The
whole rendered message is there, headers and HTML body:

```bash
tail -f storage/logs/laravel.log
```

This needs nothing installed and is enough to check that a message went out, to
whom, and in which language. It is a poor way to look at the message itself,
because you are reading rendered HTML in a log file.

### Better: Mailpit

[Mailpit](https://mailpit.axllent.org/) is a fake SMTP server with a web inbox.
It catches everything the application sends and shows it as a mail client
would, which is the only way to see what the member actually sees.

Run it with Docker:

```bash
docker run -d --name library-mailpit \
  -p 127.0.0.1:1025:1025 \
  -p 127.0.0.1:8025:8025 \
  axllent/mailpit
```

Then point the application at it in `.env`:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=1025
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_SCHEME=null
```

Run `php artisan config:clear` after editing `.env`, then open
**<http://localhost:8025>**. Mail appears there within a second of the queue
worker handling the job.

The container keeps running between sessions; `docker start library-mailpit`
brings it back after a reboot.

### What the test suite uses

Neither. `phpunit.xml` sets `MAIL_MAILER=array`, so tests build and render
messages fully and keep them in memory. `tests/Feature/NotificationsTest.php`
reads the rendered body straight out of that transport, which is how the
Filipino and English assertions check real output rather than a locale value.

Never point the test suite at Mailpit: a suite that depends on a container
being up fails for the wrong reason when it is not.

## Running the queue

Nothing is sent until a worker runs the job.

`composer run dev` starts one for you, alongside the dev server, Vite and the
log viewer:

```bash
composer run dev
```

**It runs `queue:listen --tries=1`.** That `--tries=1` is Laravel's default for
the dev script and it _overrides_ the retry policy the notifications declare
(`App\Notifications\Concerns\RetriesQuietly`: 3 tries, backing off 1, 5 and 15
minutes). So in `composer run dev` a failed send goes straight to `failed_jobs`
with one attempt. That is usually what you want locally — you would rather see
the failure now than wait 21 minutes for it — but it means **`composer run dev`
is not where you test the retry behaviour.** For that, run a worker yourself:

```bash
php artisan queue:work
```

With no `--tries`, each notification's own `$tries` and `backoff()` apply.

`QUEUE_CONNECTION=database` is the default, so jobs are rows in the `jobs`
table and you can count what is waiting:

```bash
# How many jobs are queued, by queue name.
php artisan queue:monitor default
```

## The daily schedule

Three commands run every day, all on the **library's own clock**
(`config('library.timezone')`, Asia/Manila), registered in
`routes/console.php`.

| Time (Asia/Manila) | Command                        | What it does                                                                                                                                |
| ------------------ | ------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------- |
| 00:30              | `library:expire-holds`         | Lets every hold that has run out lapse, and passes each copy to the next member in the queue (or back to the shelf). Notifies both members. |
| 08:00              | `library:send-overdue-notices` | Notifies members of loans that are now overdue, with the fine accrued so far. Repeats every 3 days while the book is still out.             |
| 09:00              | `library:send-due-reminders`   | Reminds members whose loans fall due tomorrow. Once per loan, ever.                                                                         |

Why each is at the hour it is:

- **00:30 — expiring holds.** A hold lasts whole calendar days, so the
  earliest it can have run out is the instant a new library day begins. It is
  also the only hour a member can never be surprised by: they keep the copy
  through the whole of their last day and it is only taken away overnight,
  when the library is shut and nobody is on their way in.
- **08:00 — overdue notices.** Before the reminders, because a member with an
  overdue book is losing money every day and that is the message worth reading
  first. At the top of the working day, so the notice and the desk it asks the
  member to walk to are open at the same time.
- **09:00 — due-soon reminders.** Mid-morning on the day before the book is
  due. The reminder exists to be acted on, and both things a member can do —
  return it or renew it — want a working day in front of them. It is
  deliberately **not** 00:30: a member reading "your book is due tomorrow"
  timestamped half past midnight learns nothing they could not have learned at
  nine, and has either been woken by it or will find it buried by morning.
  Half past midnight is right for expiring a hold precisely because nobody is
  awake to be surprised; that is what makes it wrong for a message meant to be
  read. The hour's gap after the overdue notices keeps the two apart, so a
  member with one book overdue and another due tomorrow gets two messages
  about two books rather than a pair arriving together as one confusing
  dunning letter.

`timezone(config('library.timezone'))` on every entry is what makes these the
library's hours rather than UTC's. Without it, 09:00 would be 17:00 in Manila
and every "due tomorrow" email would arrive on the evening of the day it was
about.

`withoutOverlapping()` on every entry stops a slow run being started again on
top of itself. All three are safe to run twice anyway — an expired hold is
skipped rather than released again, and both notice commands claim each row
with a conditional `UPDATE` before sending — so this is about not doing the
same work twice rather than about correctness.

### Running the scheduler locally

The scheduler is not a daemon that Laravel starts for you. In production one
cron entry runs `schedule:run` every minute; locally you run a worker that
does the same thing in the foreground:

```bash
php artisan schedule:work
```

It stays running, wakes every minute, and runs whatever is due. Leave it in
its own terminal next to a queue worker — remember that **the commands only
queue notifications; a worker still has to send them**:

```bash
# Terminal 1: the scheduler decides what runs.
php artisan schedule:work

# Terminal 2: the queue actually sends it.
php artisan queue:work

# Terminal 3: watch the mail arrive.
open http://localhost:8025   # Mailpit, see above
```

Waiting until 09:00 Manila time to see a reminder is not a development loop.
Run the command directly instead — it is the same command the scheduler runs,
with the same effects:

```bash
php artisan library:send-due-reminders
php artisan library:send-overdue-notices
php artisan library:expire-holds
```

Each prints a one-line summary (`Reminded 3 member(s): 0 skipped, 0 failed.`)
and writes the same counts to the log.

To see what is scheduled and when it next runs:

```bash
php artisan schedule:list
```

Note that `schedule:list` prints times in **UTC**, so the three entries show
as 16:30, 00:00 and 01:00 — those are 00:30, 08:00 and 09:00 in Manila. That
is the timezone conversion working, not a misconfiguration.

To run everything that is due right now, once, without waiting:

```bash
php artisan schedule:run
```

#### Nothing happens when you run a command twice

That is the point, and it will look like a bug the first time. Each command
claims every row it is about to act on with a conditional `UPDATE` before
sending anything, so a second run finds the work already claimed and reports
it as skipped:

```
Reminded 0 member(s): 3 skipped, 0 failed.
```

To actually see a second reminder while developing, clear the claim rather
than re-running the command:

```bash
php artisan tinker --execute 'App\Models\Loan::query()->update(["due_reminder_sent_at" => null]);'
```

The overdue notice uses `overdue_notice_sent_at` the same way, except that it
is a "last sent" clock rather than a one-time flag: it re-sends by itself once
`library.overdue_notice_interval_days` have passed.

## Failed jobs

A job that runs out of attempts is moved to the `failed_jobs` table. It is not
retried again and nothing is lost: the payload is kept so it can be run again
later.

**A failed notification never undoes the thing it was announcing.** The loan is
still borrowed, the hold is still promoted, the copy has still moved. That is
not luck — it is guaranteed twice over:

- The events that trigger notifications implement
  `Illuminate\Contracts\Events\ShouldDispatchAfterCommit`, so a notification is
  only ever queued for a transaction that has already committed.
- The sending happens in a worker, in another process, after the request or the
  scheduled command has finished. There is no transaction left to roll back.

`tests/Feature/NotificationsTest.php` proves this end to end against a real
queue and a mail server that cannot be reached.

### A failed send releases its claim

Some messages must not be sent twice, so the row they are about is marked as
notified _before_ the job is queued. If the job then fails for good, that mark
is set back to null by the notification's `failed()` method, so the message
can be sent again rather than being lost silently:

| Notification                   | Column released                | Effect of the release                                                      |
| ------------------------------ | ------------------------------ | -------------------------------------------------------------------------- |
| `ReservationReadyNotification` | `reservations.notified_at`     | The member can be told about their hold late instead of never.             |
| `OverdueNoticeNotification`    | `loans.overdue_notice_sent_at` | The loan is back in tomorrow's batch instead of waiting the full interval. |
| `LoanDueSoonNotification`      | _(not released, by design)_    | A failed reminder is not resent; see business-rules.md.                    |

Two things to know when you see this in a log:

- It only happens after the **last** attempt, so you will see three failures
  before the claim moves. The line in the log is
  `Released a notification claim after the send failed for good.`
- It only happens for the **mail** channel. Laravel queues one job per
  channel; a `database` job failing on its own does not re-arm a message the
  email already delivered.

**What it does not cover:** a worker killed outright (`SIGKILL`, OOM, an
evicted container) never runs `failed()` at all, so a claim taken moments
before can be stranded. There is no detection for that today — it is a
recorded gap in business-rules.md. If you suspect it, the columns above are
plain timestamps and can be cleared by hand:

```bash
php artisan tinker --execute 'App\Models\Reservation::query()->whereKey(42)->update(["notified_at" => null]);'
```

### Inspecting them

```bash
# Everything that failed, with id, queue, class and the time it gave up.
php artisan queue:failed
```

The output's `ID` column is what the retry commands take. To read the full
exception and payload for one:

```bash
php artisan tinker --execute 'dump(DB::table("failed_jobs")->find(1));'
```

### Retrying them

```bash
# One job, by id.
php artisan queue:retry 1

# Several.
php artisan queue:retry 1 2 3

# Everything that failed.
php artisan queue:retry all

# Everything that failed on one queue.
php artisan queue:retry --queue=default
```

`queue:retry` pushes the job back onto the queue; a worker has to be running
for it to actually go. Fix whatever made it fail first — retrying into a mail
server that is still down just fails it again.

To throw them away instead:

```bash
php artisan queue:forget 1   # one
php artisan queue:flush      # all of them, permanently
```

## When nothing arrives

Work down this list; it is roughly most to least common.

1. **No worker is running.** `php artisan queue:work`, or use
   `composer run dev`. Check `jobs` is not just filling up:
   `php artisan tinker --execute 'echo DB::table("jobs")->count();'`
2. **It already failed.** `php artisan queue:failed`.
3. **The worker is running old code.** A queue worker loads the application
   once and keeps it. After changing a notification, a listener or an event,
   restart it — `queue:work` needs it, `queue:listen` (what `composer run dev`
   uses) does not.
4. **`.env` changed and the config is cached.** `php artisan config:clear`.
5. **Mailpit is not up.** `docker start library-mailpit`, and check
   <http://localhost:8025> loads.
6. **The event never fired.** The notification is downstream of a domain event;
   if the action's transaction rolled back, nothing was ever queued, which is
   correct. `storage/logs/laravel.log` will usually show why.
7. **It was a scheduled message, and nothing is running the schedule.** A
   reminder or an overdue notice only exists when a command runs.
   `php artisan schedule:work`, or run the command directly — see
   [the daily schedule](#the-daily-schedule).
8. **It was a scheduled message and the row is already claimed.** Each command
   marks a row as notified before sending, so the second run of the day sends
   nothing and reports it as skipped. That is correct behaviour, not a fault;
   [clear the claim](#nothing-happens-when-you-run-a-command-twice) to see it
   again.
9. **The member was already told.** A ready-to-collect message is sent at most
   once per promotion (`reservations.notified_at`). If that column is set,
   the member has had it — check their `notifications` rows rather than
   re-running the action. If the send _failed_ for good, that column has
   already been set back to null for you (see below), so a retry will go.
