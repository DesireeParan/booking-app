# 009 — `library.timezone` is separate from `app.timezone`

## Context

[Decision 008](008-calendar-days-on-the-library-clock.md) established that
every rule involving days is counted on the library's own calendar, Asia/Manila.

Laravel already has a timezone setting: `config('app.timezone')`. The obvious
move is to set it to `Asia/Manila` and be done — one setting, one answer, no
second concept to explain.

## Decision

**Two settings, with different jobs.**

| Setting            | Value         | Governs                             |
| ------------------ | ------------- | ----------------------------------- |
| `app.timezone`     | `UTC`         | How timestamps are **stored**       |
| `library.timezone` | `Asia/Manila` | Which day a member is **living in** |

Changing `app.timezone` never changes a fine. Changing `library.timezone`
never changes how anything is stored. A test asserts both.

## Why

**They answer different questions, and conflating them means one of the two
gets the wrong answer.**

Storing timestamps in UTC is right for the same reason it is always right: a
moment in time is unambiguous, sortable, comparable, and stays correct if the
library moves, opens a branch, or is ever displayed in another zone. Setting
`app.timezone = Asia/Manila` would write local times into the database, and
every future question about _when_ something happened would need to know which
zone the server believed in at the time of writing.

But storage format says **nothing** about which day a member standing at the
desk is living in. That is a property of the library, not of the database. At
7am Tuesday in Manila it is still 11pm Monday in UTC — and the member is
unambiguously having a Tuesday.

**Keeping them separate makes the dependency explicit.** Because the business
rules read `library.timezone` by name, it is visible in the code exactly which
behaviour depends on the library's calendar: `CalculateLateFine`,
`Loan::firstOverdueMomentUtc()`, `Loan::scopeDueSoon()`,
`ExpireHold::startOfLibraryDay()`, the schedule entries in
`routes/console.php`, and the date formatting in every notification. If both
concerns read `app.timezone`, that list would be invisible — indistinguishable
from code that merely formats a timestamp.

**It also makes the rules portable.** If this library were to run a second
branch in another zone, `library.timezone` is the thing that would become
per-branch. `app.timezone` would not move at all. Having them as one setting
would make that change a rewrite instead of a configuration question.

**And it protects against an accidental global change.** `app.timezone` is a
framework setting that somebody might plausibly change for an unrelated reason
— a logging preference, a third-party package's expectation. If fines depended
on it, that change would silently alter what members are charged. The test
`the application timezone has no effect on the fine` exists precisely to
guarantee it cannot.

## Consequences

**Good:**

- Timestamps stay UTC, which is correct and conventional, while the rules stay
  on the calendar members live in.
- Every day-dependent rule is greppable: search for `library.timezone`.
- `app.timezone` can be changed by anybody for any reason without touching
  money. Tested, not assumed —
  [`ReturnBookTest`](../../tests/Feature/ReturnBookTest.php) parameterises
  `app.timezone` across several zones and asserts the fine is identical.
- The schedule runs on library hours
  (`timezone(config('library.timezone'))` on every entry), so 09:00 means 9am
  in Manila rather than 5pm.

**Costs:**

- **Two settings to explain**, and the first reaction to seeing them is that
  one is redundant. This file exists for that reaction.
- **A conversion is needed at every boundary**, and getting it wrong is easy
  and quiet. `ExpireHold::startOfLibraryDay()` and
  `CalculateLateFine::dayOnLibraryClock()` both do the same dance — move to
  the library zone, take the day boundary there, convert back to UTC for
  comparison. They are deliberately not shared, because they answer different
  questions, but they are the same idea written twice.
- **`schedule:list` prints in UTC**, so the three entries show as 16:30, 00:00
  and 01:00 rather than 00:30, 08:00 and 09:00. That is the conversion working
  and it looks like a misconfiguration. Noted in
  [queues-and-mail.md](../queues-and-mail.md).

**What has to stay true:**

- **`app.timezone` stays UTC.** If it is ever changed, the test that pins fines
  against it will fail, which is the intended alarm.
- **Anything shown to a member is rendered on `library.timezone`.** A member
  told a different day from the one they are judged by has been misled. Email
  dates already do this; the UI phase must too.
