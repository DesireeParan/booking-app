# 007 — Rules live in Action classes, called by both doors

## Context

The application has two entry points: Inertia pages for people and GraphQL for
programs ([005](005-vue-starter-kit-fortify-session-auth.md),
[006](006-sanctum-tokens-for-graphql.md)). Both can borrow, return, renew,
reserve and cancel.

The conventional Laravel arrangement puts logic in controllers. Lighthouse's
conventional arrangement puts it in resolvers. Following both conventions means
**the same rule written twice**, which is where this project started.

## Decision

Every circulation rule lives in a class under `app/Actions`. Controllers and
GraphQL resolvers call the action and add **nothing** — no checks, no
defaulting, no deciding who the member is. A controller's whole job is to
translate a refusal into the shape its door expects.

Eight actions, listed in
[architecture.md](../architecture.md#where-the-rules-live-appactions).

Each one owns its transaction, re-reads under a row lock, refuses by throwing a
typed exception, takes locks in a consistent order, and fires its events inside
the transaction.

## Why

Because the alternative was tried, and it diverged three times. These are not
hypothetical:

### Locale

The language a message appeared in was decided at the door. Web pages read it
from the session via `SetLocale`; GraphQL, having no session, fell back to the
application default. **The same refusal reached a Filipino member in Filipino
through the website and in English through the API.**

The fix was not "copy the locale logic into the resolver" — it was realising
the language is a property of _the person being spoken to_, not of the request.
Refusals are now translated for whoever asked, notifications for whoever
receives them, and `User` implements `HasLocalePreference` so even a queued job
with no request at all gets it right.

### Authorization

The two doors were built at different times and each grew its own idea of who
could do what — route middleware on one side, resolver checks on the other.
They disagreed: **a member could be refused at the desk and allowed through
GraphQL for the same operation.**

The fix was moving every such decision into a policy — `LoanPolicy`,
`ReservationPolicy`, `BookPolicy` — asked by both doors, with `@canModel` /
`@canFind` on the GraphQL side and middleware plus policy calls on the web
side.

### Queue position

A member's place in the reservation queue was computed in the controller that
rendered the page. The GraphQL resolver computed it separately, and **the two
did not count the same rows** — one included `ready` reservations and the other
did not, so the same member was 2nd on one door and 1st on the other.

It is now derived in exactly one place,
`Reservation::scopeWithQueuePosition()`, as a correlated subquery both doors
select.

### What the three have in common

**A rule implemented at the door is a rule the other door does not have.**

None of them was a dramatic failure. There was no outage, no exception, no red
test. Each was a member seeing two different answers from one system, found by
accident while checking something else, followed by working out which answer
was correct. That is the expensive failure mode: silent, plausible, and only
discoverable by comparing the two doors on purpose.

Putting rules in actions makes the divergence _impossible to write_ rather than
merely discouraged, because there is no second place to put it.

## Consequences

**Good:**

- A rule changed once changes everywhere. `max_active_loans` 3 → 99 on the
  `ci-failure-proof` branch broke the full suite, including the two-process
  lock tests — direct evidence the rule is genuinely shared.
- **The UI can ask the rule instead of reimplementing it.**
  `LoanResource` shows `can_renew` by calling `RenewLoan::refusalFor()` — the
  same method `handle()` runs under its locks — so the button and the rule
  cannot drift. A test swaps a rule inside the action and watches the page
  change with it.
- Locks are possible at all. Transaction and lock ordering are properties of an
  action; spread across two controllers they could not have been reasoned
  about.
- The actions are the natural unit for mutation testing. CI scores mutations of
  `App\Actions` specifically, because that is where the rules are.

**Costs:**

- **More indirection for simple operations.** Reserving a book is a controller
  that calls an action that opens a transaction — three files to read for what
  could have been eight lines in a controller.
- **The discipline is not enforced by anything.** Nothing stops a future
  controller adding an `if`. The only defences are review and the fact that a
  rule added at a door is invisible to the other door's tests.
- **Actions can grow.** `ExpireHold` is 9.7KB, most of it reasoning in
  docblocks, and it is close to the size where it would want splitting.

**What has to stay true:**

- **A controller or resolver must never decide who the member is.** It is
  always `$request->user()` or `ActingUser::from($context)`. The moment a
  member becomes an argument, one door can act on behalf of another member and
  the other cannot.
- **`PromoteNextReservation` must stay shared** between return, cancel and
  expire. Two implementations of "who gets this copy next" would drift, and the
  failure is a copy shelved while somebody queues for it.
- **New flows get a new action**, not a method on a controller.
