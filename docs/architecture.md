# Architecture

How the pieces fit together, and why they are arranged this way. If you read
one file before touching the code, read this one.

## The system in a paragraph

The library holds **titles**, and of each title it owns some number of
**physical copies**. Members borrow copies, queue for titles, renew what they
have, and are emailed when something happens to a book of theirs. Librarians
work a desk that lends and takes back. The rules that govern all of that — who
may borrow, when a fine is owed, who gets a copy that comes free — live in
plain PHP classes in `app/Actions`, and everything else in the application is
a way of reaching those classes.

## The two doors

There are exactly two ways into this system, and they exist for two different
callers.

|                    | **Inertia pages**                          | **GraphQL**                          |
| ------------------ | ------------------------------------------ | ------------------------------------ |
| For                | People, in a browser                       | Programs, and the GraphiQL console   |
| Routes             | `routes/web.php`                           | `POST /graphql` (Lighthouse)         |
| Authenticates with | A session cookie (Fortify)                 | A Sanctum personal access token      |
| Looks like         | Vue pages rendered server-side via Inertia | A single typed endpoint              |
| Refusal appears as | A validation error on a form field         | A GraphQL error carrying the message |

Both doors reach the same Action classes, so a rule is enforced identically
through either. That is the whole point of the arrangement, and it was not free
— see [Why this structure exists](#why-this-structure-exists).

### Why there are two at all

The browser pages are what the library actually uses: a member's loans page, a
catalogue, a check-out desk. They are server-rendered through Inertia, so there
is no separate frontend application to keep in step and no API to version for
the sake of the site's own screens.

GraphQL exists for everything that is not a browser — a future mobile client, a
script that reconciles the catalogue, a colleague exploring the data in
GraphiQL. It is deliberately not the engine behind the Vue pages, which would
have made every page a second network hop away from its own data.

### Why they authenticate differently

**Pages use a session cookie** because a person signs in once and stays signed
in, and because a cookie is the only credential a browser will attach to a
navigation automatically. Fortify issues and manages it.

**GraphQL uses a bearer token** because the callers it exists for have no
browser and no session to speak of. A script cannot "log in" in any meaningful
sense; it holds a credential and presents it.

`/graphql` therefore has **no session middleware at all**. Signing in through
the website does not authenticate a GraphQL request, which surprises people the
first time. `config/lighthouse.php` sets `'guards' => ['sanctum', 'web']`, so
`@guard` tries the token first and the web guard second; when neither matches,
the error is `Unauthenticated.` and `extensions.guards` names both.

The practical consequences:

- A token is as powerful as the password of the member who owns it. It does
  whatever that member can do. See [graphql-tokens.md](graphql-tokens.md).
- Tokens never expire (`config/sanctum.php` → `'expiration' => null`). They are
  revoked at `/settings/tokens`, not aged out.
- A queued notification has neither credential, which is why it reads the
  member's language from their own record rather than from a request. See
  [Background work](#what-is-background-work-and-what-is-request-work).

## The request flow, end to end

### Through an Inertia page

Take a member reserving a book from its page.

```
Browser
  │  POST /books/42/reserve   (session cookie)
  ▼
routes/web.php            auth middleware; route-model binds Book 42
  │
  ▼
SetLocale middleware      puts the request into the member's language
  │
  ▼
ReservationController::store
  │   finds nobody, decides nothing
  ▼
App\Actions\ReserveBook::handle($request->user(), $book)
  │   ── opens a transaction, takes locks, checks every rule ──
  │
  ├── refused  → ReservationRefused
  │                └→ ValidationException on the `book` field
  │                     └→ Inertia redirects back; Vue shows it as a form error
  │
  └── allowed  → a Reservation row
                   └→ back()->with('success', …)
                        └→ Inertia redirects back; the page re-renders
```

The controller is four lines of real work: call the action, catch the refusal,
turn it into a validation error. It holds no rule, and it never decides _who_
the member is — that is always `$request->user()`, so no request value can
place a reservation for somebody else.

### Through GraphQL

The same operation, from a script.

```
Client
  │  POST /graphql   Authorization: Bearer 12|abc…
  │  mutation { reserveBook(bookId: 42) { id queue_position } }
  ▼
Lighthouse            @guard resolves the token against the sanctum guard
  │                   @rules validates bookId is an integer that exists
  ▼
App\GraphQL\Mutations\ReserveBook::__invoke
  │   member = ActingUser::from($context)   ← never an argument
  ▼
App\Actions\ReserveBook::handle($member, $book)      ← the same action
  │
  ├── refused  → ReservationRefused (client-safe)
  │                └→ a GraphQL error carrying the reason
  │
  └── allowed  → a Reservation row
                   └→ re-read withQueuePosition(), because queue_position is
                      a selected column, not a stored one, and the row that
                      create() returned does not carry it
```

Note what is identical and what is not. The **action call is identical**. The
authentication, the validation mechanism and the shape of a refusal are not,
because those belong to the door rather than to the rule.

Authorization sits at the door too, as a policy: `@canModel` and `@canFind` in
the schema, `role:` middleware and policy calls on the web routes. An action
never asks who you are — only what the rules say about what you are doing.

## Where the rules live: `app/Actions`

Every circulation rule is in one of these classes. Both doors call them; the
scheduled commands call them; the seeder calls one of them. There is no second
implementation of any of it.

| Action                                                                | What it does                                                                                                                                                               |
| --------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| [`BorrowBook`](../app/Actions/BorrowBook.php)                         | Lends one copy to one member: checks the copy is lendable and the member is clear, creates the loan, marks the copy `on_loan`, fulfils their reservation.                  |
| [`ReturnBook`](../app/Actions/ReturnBook.php)                         | Takes a copy back: closes the loan, charges a late fine if one is owed, and hands the copy to the next member or the shelf.                                                |
| [`RenewLoan`](../app/Actions/RenewLoan.php)                           | Extends a loan's due date, unless somebody is waiting or the member is blocked. Also answers `refusalFor()` so the page can show a renew button that agrees with the rule. |
| [`ReserveBook`](../app/Actions/ReserveBook.php)                       | Puts a member in the queue for a title, if they are clear and no copy is on the shelf.                                                                                     |
| [`CancelReservation`](../app/Actions/CancelReservation.php)           | Takes a member out of the queue, and gives back any copy they were holding.                                                                                                |
| [`ExpireHold`](../app/Actions/ExpireHold.php)                         | Lets one uncollected hold lapse and passes its copy on. Driven by the nightly command.                                                                                     |
| [`PromoteNextReservation`](../app/Actions/PromoteNextReservation.php) | Decides what happens to a copy that just came free: the longest-waiting member, or back on the shelf. Called by the three actions above that free a copy.                  |
| [`CalculateLateFine`](../app/Actions/CalculateLateFine.php)           | Works out what a late return costs: calendar days late × the daily rate, capped at the book's replacement cost.                                                            |

Two of these are worth singling out.

**`PromoteNextReservation` is shared on purpose.** A copy comes free in three
ways — a return, a cancelled hold, an expired hold — and all three must do
exactly the same thing with it. It was extracted from `ReturnBook` rather than
copied, because two implementations of "who gets this copy next" would be free
to drift, and a copy quietly shelved while somebody is still queueing for it is
the sort of bug nobody notices for months. It is also where the
`ReservationReady` event fires, so every promotion reaches its member whichever
of the three caused it.

**`CalculateLateFine` is shared for the same reason.** `ReturnBook` charges
with it, the overdue notice quotes it, and the demo seeder plants fines with
it. A notice that worked the sum out for itself would have its own idea of
which calendar a day falls on, and the first anyone would know of the
disagreement is a member at the counter with a printed email quoting a
different number from the till.

### The contract an action keeps

Every action in the table follows the same shape, and new ones should:

- **It owns its transaction.** `DB::transaction(…)` wraps the whole thing.
  `PromoteNextReservation` is the exception: it is only ever called from inside
  another action's transaction, and its docblock says so.
- **It re-reads under a lock.** The model the caller passed in may be minutes
  stale. Every check runs against a row read with `lockForUpdate()` inside the
  transaction, never against the caller's copy.
- **It refuses by throwing.** Each refusal is its own exception class under
  `app/Exceptions`, carrying a message already translated for whoever will read
  it. Nothing is written on a refusal.
- **It takes locks in a consistent order** — copy, then member — so two
  transactions cannot hold one row each and wait on each other.
- **It fires domain events inside the transaction**, where they are held until
  commit. Nothing announces work that was rolled back.

## Why this structure exists

"Rules go in actions, both doors call them" reads like tidiness. It is not; it
is the fix for three divergences that actually happened in this project, each
of which cost real time.

**Locale.** The language a message appears in was first decided at the door.
The web pages read it from the session through `SetLocale` middleware; GraphQL,
which has no session, quietly fell back to the application default. The same
refusal therefore reached a Filipino member in Filipino through the website and
in English through the API. The fix was to make the language a property of the
_person being spoken to_ rather than of the request: refusal messages are
translated for whoever asked, notifications for whoever receives them, and
`User` implements `HasLocalePreference` so a queued job with no request at all
still gets it right.

**Auth.** The two doors were built at different times and each grew its own
idea of who was allowed to do what — route middleware on one side, resolver
checks on the other. They disagreed. A member could be refused at the desk and
allowed through GraphQL for the same operation. The fix was to move every
such decision into a policy (`LoanPolicy`, `ReservationPolicy`,
`BookPolicy`) and have both doors ask the same one, with `@canModel` /
`@canFind` on the GraphQL side and middleware plus policy calls on the web
side.

**Queue position.** A member's place in the reservation queue was at one point
computed in the controller that rendered the page. GraphQL's resolver computed
it separately, and the two did not count the same rows — one included `ready`
reservations, the other did not, so the same member was 2nd on one door and 1st
on the other. It is now derived in exactly one place,
`Reservation::scopeWithQueuePosition()`, as a correlated subquery that both
doors select. It is deliberately **not stored**: storing it would mean
renumbering every later reservation on every cancellation, expiry, promotion
and fulfilment, and any missed path would leave the queue quietly wrong.

The pattern in all three: **a rule implemented at the door is a rule the other
door does not have.** The cost was never a dramatic outage — it was a member
seeing two different answers from one system, found by accident, and a day
spent working out which was right.

## Models and their relationships

```
Category ──< Book >──< Author          (a book has one category, many authors)
               │
               ├──< BookCopy           (the physical objects)
               │        │
               │        └──< Loan ──── Fine        (one fine per loan, at most)
               │                 │
               └──< Reservation ──┘    (reservation.copy_id, once one is set aside)
                         │
User ────────────────────┴── loans, reservations, fines
```

| Model                                          | Is                                 | Key columns                                                                       |
| ---------------------------------------------- | ---------------------------------- | --------------------------------------------------------------------------------- |
| [`Book`](../app/Models/Book.php)               | A **title** the library holds      | `title`, `isbn`, `description` (JSON, per locale), `replacement_cost` (nullable)  |
| [`BookCopy`](../app/Models/BookCopy.php)       | One **physical object** on a shelf | `barcode`, `status`, `book_id`                                                    |
| [`Loan`](../app/Models/Loan.php)               | One copy, out with one member      | `book_copy_id`, `user_id`, `borrowed_at`, `due_at`, `returned_at`, `renewals`     |
| [`Reservation`](../app/Models/Reservation.php) | A member's claim on a **title**    | `book_id`, `user_id`, `copy_id` (nullable), `status`, `notified_at`, `expires_at` |
| [`Fine`](../app/Models/Fine.php)               | Money owed on a late return        | `loan_id` (unique), `amount`, `paid_at`                                           |
| [`User`](../app/Models/User.php)               | A member or a staff member         | `role`, `locale`                                                                  |

### The book-versus-copy distinction

This is the distinction that explains most of the schema, and getting it
backwards makes nothing work.

- **A `Book` is a title.** "Noli Me Tángere" is one `Book` row, however many
  the library owns.
- **A `BookCopy` is a physical object** with a barcode on its spine. The
  library may own five of that title: five `BookCopy` rows, one `Book`.
- **A `Loan` is against a copy.** You walk out with a specific object, so
  `loans.book_copy_id` points at a `BookCopy`.
- **A `Reservation` is against a title.** You do not care _which_ of the five
  copies you get — you want the book. So `reservations.book_id` points at a
  `Book`, and `copy_id` is **null** while you are merely waiting.

A copy's `status` is one of `available`, `on_loan`, `on_hold`, `lost`,
`damaged` (`App\Enums\CopyStatus`). A reservation's `status` is one of
`waiting`, `ready`, `fulfilled`, `expired`, `cancelled`
(`App\Enums\ReservationStatus`). Both enums are mirrored in the GraphQL schema
by their PHP case names, and a test compares the two so adding a case to one
without the other fails the build.

### The `copy_id` link, and what a hold is

`reservations.copy_id` is the join between the two halves, and it is the single
most important nullable column in the schema.

- While a reservation is **`waiting`**, `copy_id` is null. Nothing is being
  kept for this member; they are a place in a queue.
- When a copy comes free and this member is next, `PromoteNextReservation`
  sets the reservation to **`ready`**, writes `copy_id` to that specific copy,
  sets `expires_at`, and marks the copy `on_hold`. _That pairing is what a hold
  is_: one named copy, kept at the desk, for one named member.
- A hold belongs to that one copy. Holds on other copies of the same title do
  not affect it, so several members can each have their own copy of a title
  waiting and each collect theirs.
- When the hold ends — collected, cancelled or expired — `copy_id` goes back to
  null and the copy moves on.

Only the member named by a `ready` reservation may borrow the copy it names.
`BorrowBook` enforces that in both directions: a copy that is `on_hold` is
lendable _only_ if a ready reservation names it, and only to that member.

## What is background work and what is request work

**In the request**, synchronously, while someone waits: everything that changes
the library's state. Borrowing, returning, renewing, reserving, cancelling. All
of it is transactional and locked, because the answer must be right and the
member is standing there.

**In the background**, in a queue worker: every email. Each notification
implements `ShouldQueue`, so a slow or unreachable mail server never slows the
desk down. The events that trigger them implement
`ShouldDispatchAfterCommit`, so a notification is only ever queued for a
transaction that already committed — **a member is never emailed about a hold
that does not exist**.

| Notification                   | Sent when                            | To                     |
| ------------------------------ | ------------------------------------ | ---------------------- |
| `LoanReceiptNotification`      | A copy is lent                       | The borrower           |
| `ReservationReadyNotification` | A member is promoted to a held copy  | The promoted member    |
| `HoldExpiredNotification`      | A hold lapses uncollected            | The member who lost it |
| `LoanDueSoonNotification`      | The day before a loan falls due      | The borrower           |
| `OverdueNoticeNotification`    | A loan is overdue, then every 3 days | The borrower           |

**On a schedule**, because the passage of time is the trigger and nothing
_happens_ at the moment a loan becomes due (`routes/console.php`, all on the
library clock):

| Time (Asia/Manila) | Command                        | Does                                          |
| ------------------ | ------------------------------ | --------------------------------------------- |
| 00:30              | `library:expire-holds`         | Lapses uncollected holds; passes each copy on |
| 08:00              | `library:send-overdue-notices` | Notifies overdue loans, with the fine so far  |
| 09:00              | `library:send-due-reminders`   | Reminds loans falling due tomorrow            |

A queued job has no request, no session and no browser, so the usual way this
application picks a language is unavailable to it. The language comes from the
recipient's own record instead (`users.locale`, via `HasLocalePreference`).
This is the one place in the application where the language is the
**recipient's** rather than the **actor's**: a librarian working in English who
returns a book causes a Filipino member to be emailed in Filipino.

The detail of running all this — workers, Mailpit, failed jobs, clearing claims
— is in [queues-and-mail.md](queues-and-mail.md).

## Where everything else lives

| Directory                       | Holds                                                                                                                       |
| ------------------------------- | --------------------------------------------------------------------------------------------------------------------------- |
| `app/Actions`                   | The business rules. Start here.                                                                                             |
| `app/Exceptions`                | One class per refusal, grouped by base class (`BorrowingRefused`, `ReturnRefused`, `RenewalRefused`, `ReservationRefused`). |
| `app/Http/Controllers`          | Thin: call an action, turn a refusal into a validation error.                                                               |
| `app/GraphQL/Mutations`         | Thinner: call the same action, let the refusal surface as a GraphQL error.                                                  |
| `app/GraphQL/Queries`           | Builders for the paginated queries (`Books`, `MyLoans`, `MyReservations`).                                                  |
| `app/Policies`                  | Who may do what. Asked by both doors.                                                                                       |
| `app/Events`, `app/Listeners`   | Domain events and what reacts to them.                                                                                      |
| `app/Notifications`             | The five messages, their retry policy and their claim-release behaviour.                                                    |
| `app/Console/Commands`          | The three scheduled commands. They hold no rules; they drive actions.                                                       |
| `config/library.php`            | Every number, with its reasoning in a comment.                                                                              |
| `graphql/schema.graphql`        | The GraphQL schema.                                                                                                         |
| `lang/en.json`, `lang/fil.json` | Every member-facing string.                                                                                                 |
| `tests/`                        | `Unit`, `Feature`, and `Concurrency` — see [testing.md](testing.md).                                                        |
