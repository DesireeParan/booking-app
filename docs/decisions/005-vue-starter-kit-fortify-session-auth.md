# 005 — Vue starter kit with Inertia; Fortify session auth, not JWT; not Breeze

## Context

The application needed a frontend stack and an authentication system, chosen
before any page or route existed. Laravel offers several starting points, and
the authentication choice is hard to reverse once pages depend on it.

The options considered were Laravel Breeze, the Vue starter kit (Inertia +
Vue + Fortify), a separate SPA talking to a JSON API, and JWT-based auth.

## Decision

Three parts:

1. **The Vue starter kit**: Inertia + Vue 3, server-side routing, no separate
   frontend application.
2. **Fortify for session authentication** — a cookie, issued on sign-in.
3. **Not Breeze**, and **not JWT**.

## Why

### Inertia over a separate SPA

Inertia gives a single-page feel without a second application. Routes stay in
`routes/web.php`, controllers return `Inertia::render()` instead of a Blade
view, and the Vue page receives props. There is no client-side router to keep
in step with the server's, no API to version for the sake of the site's own
screens, and no duplicated authorization logic in the frontend.

A separate SPA would have meant every page becoming a network hop away from
its own data, and — the real cost — **a second place for rules to live**. This
project already found three divergences caused by logic drifting to the edges
([architecture.md](../architecture.md#why-this-structure-exists)); giving the
frontend its own copy of "can this member renew?" would have guaranteed more.

### Fortify over Breeze

Breeze scaffolds controllers, routes and views **into your application**, as
code you then own and maintain. Fortify provides the same features as a
package, with the routes and logic behind it, and leaves the views to you.

Fortify was chosen because:

- **The authentication views are not where this project's interest lies.**
  Owning scaffolded copies of login and registration controllers means owning
  their maintenance for no benefit, since none of them needed customising.
- **What _was_ customised is cleanly separable.** The registration pipeline
  needed to store `locale` and `role` on the new user, and that is a single
  action class in `app/Actions/Fortify`, registered in
  `FortifyServiceProvider` — not a modified copy of a scaffolded controller.
- **It stays out of the way of Inertia.** Fortify is view-agnostic, so the Vue
  pages are rendered by this application's own conventions rather than by
  whatever Breeze scaffolded.

Breeze is the better choice when you want to read and modify the
authentication code. Here the authentication code is not the subject.

### Session cookies over JWT

The browser is the only consumer of this authentication, and for a browser a
session cookie is strictly better:

- **It is revocable immediately.** Deleting the session row ends access on the
  next request. A JWT is valid until it expires, by design — revoking one
  before then means keeping a denylist, which is a session table with extra
  steps and worse ergonomics.
- **The browser attaches it automatically**, including on navigations. A JWT
  has to be stored somewhere by JavaScript and attached by hand; stored in
  `localStorage` it is readable by any XSS, and stored in a cookie it is a
  session cookie with a worse revocation story.
- **Server-side state is not a problem here.** The usual argument for JWT is
  statelessness for horizontal scale. This is a library with one database that
  everything already depends on; a session row in that same database costs
  nothing.
- **Laravel's whole middleware stack assumes it.** CSRF protection, `auth`
  middleware, `$request->user()`, and Inertia's shared props all work without
  configuration.

JWT would have bought statelessness this application has no use for, and paid
for it with revocation it genuinely needs.

**Programs are a different caller and get a different answer** — that is
[decision 006](006-sanctum-tokens-for-graphql.md).

## Consequences

**Good:**

- One application, one router, one place rules live.
- Signing out, or an administrator ending a session, takes effect at once.
- The authentication surface is a package, not scaffolded code to maintain.
- Customisation that _was_ needed (locale and role at registration) is one
  small, testable action class.

**Costs:**

- **Inertia is a commitment.** Pages are coupled to this backend; they are not
  reusable against a different API. Fine here, and the reason GraphQL exists
  separately for programs.
- **Two auth systems now exist** — sessions for pages, Sanctum tokens for
  GraphQL — which surprises people the first time they sign in to the website
  and find `/graphql` still refuses them. Documented in
  [architecture.md](../architecture.md#why-they-authenticate-differently) and
  [graphql-tokens.md](../graphql-tokens.md).
- **Fortify's views are this project's responsibility**, and they are currently
  plain, because the UI phase has not happened
  ([decision 002](002-backend-first-phase-order.md)).

**What has to stay true:**

- `/graphql` must keep _no_ session middleware. Adding it would make a browser
  session authenticate API calls and quietly reintroduce CSRF considerations
  that the token design avoids entirely.
