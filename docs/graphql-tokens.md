# Using the GraphQL API with a token

`/graphql` has no session middleware, so a browser sign-in does not
authenticate it. Requests are authenticated with a Laravel Sanctum personal
access token sent as a bearer token. `@guard` accepts the `sanctum` guard and
the `web` guard (`guards` in `config/lighthouse.php`). When neither matches the
error is `Unauthenticated.` and `extensions.guards` lists `["sanctum", "web"]`.

## Create a token

1. Sign in and open `/settings/tokens`.
2. Give the token a name that tells you what it is for, for example
   `GraphiQL on my laptop`. The name is required.
3. Press **Create token**. The token is shown **once**, in the form
   `12|abc...`. Copy it now. It is not stored anywhere in readable form, only a
   hash is, so nobody, including you, can show it again. If you lose it, revoke
   it and create another.

The same page lists your tokens (name, last used, created) and has a **Revoke**
button for each. Revoking deletes the token; the next request that uses it is
refused. You can only see and revoke your own tokens.

## Use it in GraphiQL

1. Open `/graphiql`.
2. Open the **Headers** panel at the bottom of the editor.
3. Add:

    ```json
    { "Authorization": "Bearer 12|abc..." }
    ```

    (paste your own token after `Bearer `).

4. Run a query, for example:

    ```graphql
    {
        myLoans {
            data {
                due_at
                bookCopy {
                    book {
                        title
                    }
                }
            }
        }
    }
    ```

    Queries run as the member who owns the token, in that member's saved
    language, and `myLoans` only ever returns that member's loans.

## Treat a token like a password

**A token is as powerful as your password.** Anyone holding it can do through
GraphQL whatever you can do, including borrowing books in your name, and if you
are staff, whatever staff can do.

- Do not commit it to git, put it in `.env.example`, or paste it into chat,
  issues, screenshots or screen shares.
- GraphiQL's Headers panel is remembered by your browser; clear it on a shared
  machine.
- Create one token per use so you can revoke one without breaking the others.
- If a token may have leaked, revoke it at `/settings/tokens` straight away.

## Notes

- Tokens do not expire (`sanctum.expiration` is `null`). Revoke tokens you no
  longer use.
- GraphiQL is registered by the `mll-lab/laravel-graphiql` package in every
  environment unless `GRAPHIQL_ENABLED=false` is set. Set it to `false` in
  production. The endpoint itself stays protected by authentication either way.
