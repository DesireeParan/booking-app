# 012 — Staff bypass no renewal rules; there is no unaudited override

## Context

A librarian can renew a loan on a member's behalf, through
`POST /desk/loans/{loan}/renew`. Members can renew their own loans from their
page.

Real library staff routinely make exceptions — waive a fine, extend a loan for
someone with a good reason. The natural way to support that is an override: a
boolean argument, or a `force` flag, that lets staff through the five renewal
rules.

## Decision

**Staff are exempt from none of the rules.** `LoanPolicy::renewForMember`
decides _who may ask_, and that is all it does. The desk gets exactly the same
refusals a member would.

`RenewLoan::handle()` takes only the loan and the person asking:

```php
public function handle(Loan $loan, User $actor): Loan
```

There is **no override parameter**, so there is nothing to pass accidentally
and nothing to pass deliberately.

## Why

**Nothing in the schema records who overrode a rule or why.** There is no
`overrides` table, no audit column, no reason field. An override added today
would be an exception that leaves no trace: the loan would simply have a longer
due date than the rules allow, indistinguishable from a bug, with no way to
find out later who did it or on what grounds.

That is worse than having no override at all. The point of a rule is that
departures from it are visible. An unaudited override makes the rule
unenforceable _and_ makes the data unexplainable — six months on, nobody can
tell whether a 35-day loan was a kindness or a defect.

**The things staff would want to override are better fixed at their cause.**
Each of the five refusals has a real-world remedy that leaves the data honest:

| Refusal          | What staff actually want   | The honest fix                                                |
| ---------------- | -------------------------- | ------------------------------------------------------------- |
| Unpaid fine      | "They'll pay next week"    | Take the payment, or mark the fine paid — which _is_ recorded |
| Overdue          | "They've got it with them" | Take the book back and lend it again                          |
| Someone waiting  | "The queue can wait"       | It cannot; that member is owed their turn                     |
| Renewal limit    | "They need longer"         | Return and re-borrow, which is a new loan and visible as one  |
| Already returned | —                          | Not a judgement call                                          |

In every case the override would hide a state change that the system has a
proper way to record.

**The "someone is waiting" rule in particular must not be overridable**, since
the whole point of the reservation queue is that it is fair. A staff override
there is one member quietly jumping another, which is exactly what a queue
exists to prevent.

**Keeping it out of the signature is the enforcement.** A policy flag or a
default-false argument is one code review away from being passed `true`
somewhere convenient. A method that cannot express the concept cannot be
accidentally talked into it.

## Consequences

**Good:**

- Every renewal in the database obeys the same five rules, so the data means
  one thing.
- The desk and the member's page give identical answers, which makes the
  behaviour explainable: _the system said no, and it would have said no to me
  too._
- No audit infrastructure is needed, because there is nothing to audit.

**Costs:**

- **Staff genuinely cannot make an exception.** A member with a good reason and
  a sympathetic librarian is told no, and the only paths are the remedies in
  the table above. For a real library that is a meaningful limitation, and this
  decision is the kind that gets revisited the first time it causes friction at
  a counter.
- **Some remedies are clumsier than the override would be.** "Return it and
  lend it again" is two desk operations, creates a second loan row, and resets
  the renewal count — which arguably misrepresents what happened just as much
  as an override would, only in a different direction.

**What has to stay true:**

- **If an override is ever added, it arrives with three things together**: its
  own policy ability, a recorded actor, and a recorded reason. Adding it is a
  deliberate change to this decision, not something that happens by passing a
  different argument.
- `refusalFor()` stays the single source of the rules, called both by
  `handle()` under locks and by `LoanResource` for the `can_renew` flag — so
  the button staff see matches what the action will do.
