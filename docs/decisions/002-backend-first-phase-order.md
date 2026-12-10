# 002 — Backend first, UI afterwards

## Context

The application needs both a working set of circulation rules and a usable
interface. Either could have been built first. The usual instinct is to build
screens early, because a screen is something to show and a rule is not.

The project was organised into phases, and the order of those phases had to be
chosen before Phase 0 began.

## Decision

Build the backend completely first — schema, actions, locks, scheduled work,
notifications, tests — through Phases 0–4. Only then design the UI. The Vue
pages that exist today are deliberately plain: enough to exercise each route,
not a designed interface.

## Why

**The rules are the part that is expensive to get wrong.** A badly laid-out
page is visibly bad and is fixed in an afternoon. A borrowing rule that is
enforced at the desk but not through GraphQL is invisible, ships, and is found
by a member who got two different answers. Three divergences of exactly that
kind did happen — locale, authorization and queue position — and all three were
caught _because_ the backend was being built against two entry points at once
rather than behind one set of screens. See
[architecture.md](../architecture.md#why-this-structure-exists).

**A UI designed against unsettled rules gets designed twice.** The renewal
button is the clearest example. It only has a sensible design once you know
that `can_renew` is **advisory** — computed without locks, true when the member
clicks and possibly false a moment later. A page designed before that was
settled would have shown a button that promised something the action could
refuse, and the fix would have been a redesign rather than a tweak.

**Locks cannot be retrofitted behind screens.** Deciding that `ReserveBook`
locks every copy of a book — and that removing it is a silent correctness
regression, not a performance tweak — came out of writing `RenewLoan` and
asking what it was ordered against. That question is natural while building
actions and nearly invisible while building pages.

**Phases 0–4 built on each other in a way the UI does not.** Reserving needs
borrowing to exist; promotion needs reserving; expiry needs promotion;
notifications need all of it. The dependency order of the backend is real. The
dependency order of the screens is not: any page could be built at any time
once the data behind it exists.

## Consequences

**Good:**

- Phases 0–4 are complete and the rules are settled, tested and documented
  before a single pixel is argued about.
- The UI work that follows has a stable, fully specified backend to build on —
  every route exists, every refusal has a message and a field, and
  [the process docs](../process/) say exactly what each screen has to handle.
- Nothing has to be unpicked. No page encodes a rule, so no page has to change
  when a rule does.

**Costs:**

- **There was nothing to show for a long time.** Five phases of work whose
  entire visible output is some unstyled Vue pages and a GraphiQL console. On a
  project with stakeholders this would have been a real problem; here it was
  only a matter of patience.
- **Some gaps are UI-shaped and have sat open the whole time.** There is no
  admin page to set a book's `replacement_cost`, so the per-book fine cap can
  only be set by a seeder or in tinker; there is no in-app notifications page
  even though every message is already written to the `notifications` table;
  and there is no desk screen for staff renewal even though the route works.
  All three are recorded in [known-gaps.md](../known-gaps.md).
- **The plain pages look unfinished, because they are.** Anyone opening the app
  before the UI phase will judge it on screens that were never meant to be
  judged.

**What has to stay true:**

- The UI phase must not start putting rules back into pages. A Vue component
  that decides whether a button should appear by reimplementing a rule
  recreates exactly the divergence this order was chosen to avoid. Ask the
  action — `can_renew` is the pattern.
