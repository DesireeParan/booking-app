# The library system, documented

A Laravel 13 application for a small library: a catalogue, a borrowing desk,
a reservation queue, late fines and the emails that go with them. It runs on
PostgreSQL, is served through Inertia + Vue for people and through a Lighthouse
GraphQL endpoint for programs, and its rules live in plain PHP classes under
`app/Actions` that both of those call.

Phases 0–4 (backend) are complete. Nothing here describes a plan; it describes
what the code does today. Where a document and the code disagree, the code is
right and the disagreement is recorded in [known-gaps.md](known-gaps.md).

## Which file answers which question

**"How does this thing fit together?"**
→ [architecture.md](architecture.md). The two entry points and why they
authenticate differently, the request flow for each, every Action class and
what it does, the models and the book-versus-copy distinction, and what runs in
the background rather than in the request.

**"What happens, step by step, when someone borrows / returns / renews a book?"**
→ [process/](process/), one file per flow. Each gives the trigger, the ordered
walkthrough including where locks are taken, every refusal with its exception
class, what else it sets off, the numbers it reads, and which tests cover it.

| Flow        | File                                             | In one line                                                            |
| ----------- | ------------------------------------------------ | ---------------------------------------------------------------------- |
| Borrow      | [process/borrow.md](process/borrow.md)           | A librarian lends one copy to one member.                              |
| Return      | [process/return.md](process/return.md)           | A copy comes back; a fine may be charged and the next member promoted. |
| Renew       | [process/renew.md](process/renew.md)             | A member gets more time, if nobody else is waiting.                    |
| Reserve     | [process/reserve.md](process/reserve.md)         | A member joins the queue for a title.                                  |
| Cancel      | [process/cancel.md](process/cancel.md)           | A member leaves the queue, or gives back a held copy.                  |
| Expire hold | [process/expire-hold.md](process/expire-hold.md) | An uncollected copy is taken back overnight and passed on.             |

**"What are the rules, and what do the numbers mean?"**
→ [business-rules.md](business-rules.md). The cross-cutting rules that belong
to no single flow: what "overdue" means, the two timezone settings, how the
late fine is calculated and capped, who may do what, and how notifications
choose their language. Per-flow rules now live in the process files above.

**"Why was it built this way?"**
→ [decisions/](decisions/). One file per significant decision, each as context
/ decision / why / consequences. The reversals are the useful ones — where a
decision was changed, both the original and the reason it changed are recorded.
Start with [decisions/README.md](decisions/README.md) for the index.

**"How do I run the tests, and what do they actually prove?"**
→ [testing.md](testing.md). Starting the PostgreSQL test database, the three
suites, what the concurrency tests prove and do not prove, what CI runs, how
mutation testing is scored — and the testing lessons this project produced the
hard way, each with the example that taught it.

**"Nothing arrived in my inbox / how do I run the queue?"**
→ [queues-and-mail.md](queues-and-mail.md). Seeing mail locally, running a
worker, the daily schedule and how to run it by hand, failed jobs, and a
checklist for when a message does not turn up.

**"How do I call the GraphQL API?"**
→ [graphql-tokens.md](graphql-tokens.md). Creating a Sanctum token, using it in
GraphiQL, and how to treat it.

**"What is still wrong or missing?"**
→ [known-gaps.md](known-gaps.md). Every open gap in one list, each with what it
is, what could go wrong, and when it should be addressed.

## If you are new, read in this order

1. [architecture.md](architecture.md) — fifteen minutes, and the rest makes sense.
2. One process file, [process/borrow.md](process/borrow.md), to see the shape
   every flow follows.
3. [business-rules.md § What "overdue" means](business-rules.md#what-overdue-means)
   — one definition that half the system depends on.
4. [testing.md](testing.md) before you write a test, and
   [known-gaps.md](known-gaps.md) before you promise anybody anything.

## The short version

- **Rules live in `app/Actions`.** Nowhere else. Controllers and GraphQL
  mutations call an action and add nothing. When that was not followed, the two
  doors diverged three separate times; see
  [architecture.md § Why the structure exists](architecture.md#why-this-structure-exists).
- **A book is a title; a copy is a physical object.** Members borrow copies and
  reserve books. Reservations only name a copy once one is set aside for them.
- **Days are calendar days on the library's clock** (`config/library.php` →
  `timezone`, Asia/Manila), never 24-hour blocks and never UTC. Timestamps are
  stored in UTC; that is a storage format, not a calendar.
- **Every number is in `config/library.php`**, with its reasoning in a comment.
- **Nothing is emailed during a request.** Notifications are queued and sent by
  a worker, in the recipient's own language.
