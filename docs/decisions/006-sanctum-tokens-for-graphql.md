# 006 — Sanctum tokens for GraphQL, not session middleware

## Context

The application already had working session authentication for its Inertia
pages ([decision 005](005-vue-starter-kit-fortify-session-auth.md)). A GraphQL
endpoint was then added at `/graphql`, served by Lighthouse.

The quickest thing would have been to put the `web` middleware group on
`/graphql`. A signed-in member would then be authenticated there automatically,
GraphiQL would work in the browser with no setup, and nothing new would need
building.

## Decision

`/graphql` gets **no session middleware**. Requests authenticate with a
**Laravel Sanctum personal access token**, sent as `Authorization: Bearer …`.

`config/lighthouse.php` sets `'guards' => ['sanctum', 'web']`, so `@guard`
tries the token first and the web guard second; when neither matches the error
is `Unauthenticated.` and `extensions.guards` lists both.

Members manage their own tokens at `/settings/tokens`: create one with a name,
see it **once**, and revoke it.

## Why

**The two doors exist for two different callers, and a session is the wrong
credential for one of them.** GraphQL exists for things that are not browsers —
a future mobile client, a reconciliation script, a colleague in GraphiQL. A
script cannot "sign in" in any meaningful sense; it holds a credential and
presents it. Session middleware would have made the endpoint work beautifully
for the one caller it was _not_ built for and not at all for the ones it was.

**A browser session on a POST endpoint drags CSRF in with it.** If a cookie
authenticates `/graphql`, then any page on the internet can make a member's
browser issue authenticated mutations, and the defence is CSRF tokens —
which an API client has no sensible way to obtain. Resolving that tension
means either exempting the endpoint from CSRF (removing the protection while
keeping the cookie, which is the worst of both) or doing what was done here:
not using the cookie. **A bearer token is not attached automatically by a
browser, so the attack does not exist.**

**Revocation should be per-credential, not per-person.** A member can create
one token per use — `GraphiQL on my laptop`, a script, a phone — and revoke
one without disturbing the others or their web session. A leaked token is a
contained incident. With session auth, the only lever is ending the session,
which also signs them out of the website.

**It keeps the two doors honestly separate.** Because a session does _not_
authenticate GraphQL, there is no possibility of a rule being enforced by
session-only middleware and silently skipped by API callers. Authorization had
to be expressed as policies that both doors ask — which is exactly the
divergence that had already bitten this project once
([architecture.md](../architecture.md#why-this-structure-exists)).

The `web` guard is kept as a _fallback_ in the guard list rather than the
primary, so GraphiQL remains usable from a signed-in browser session during
development without that being the supported path.

## Consequences

**Good:**

- No CSRF surface on the API endpoint at all.
- Per-credential revocation, visible and self-service at `/settings/tokens`.
- Every GraphQL request carries an explicit identity, so `ActingUser::from()`
  is unambiguous and no mutation ever takes a member as an argument.
- The separation forced authorization into policies both doors share.

**Costs:**

- **Using GraphiQL takes setup.** Create a token, paste it into the Headers
  panel. This surprises everybody the first time, which is why
  [graphql-tokens.md](../graphql-tokens.md) exists and walks through it.
- **Tokens never expire** (`config/sanctum.php` → `'expiration' => null`).
  They are revoked, not aged out. A token that leaks and is never noticed is
  valid indefinitely.
- **A token is as powerful as the password of its owner.** It does whatever
  that member can do, and if they are staff, whatever staff can do. There is
  no scoping or ability narrowing on these tokens today.
- **The token is shown once.** Lost means revoke and reissue — there is only a
  hash stored, so nobody including an administrator can recover it.

**What has to stay true:**

- **No session middleware on `/graphql`, ever.** Adding it reintroduces the
  CSRF problem this decision exists to avoid.
- **`GRAPHIQL_ENABLED=false` in production.** GraphiQL is registered in every
  environment by `mll-lab/laravel-graphiql` unless that is set. The endpoint
  stays authenticated either way, but the console should not be exposed.
- If token scopes are ever added, they must not become a second place
  authorization lives — policies stay authoritative.
