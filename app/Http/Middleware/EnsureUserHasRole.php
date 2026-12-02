<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    /**
     * Let the request through only if the signed-in user holds one of the roles.
     *
     * Used as `role:librarian,admin`. Each argument is turned into a Role case,
     * so a misspelt role in a route file throws instead of silently locking
     * everyone out. A signed-in user without the role gets a 403, not a
     * redirect: sending them to the login page would be misleading.
     *
     * @param  Closure(Request): Response  $next
     *
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $allowed = array_map(fn (string $role): Role => Role::from($role), $roles);

        abort_unless($user->hasRole(...$allowed), 403);

        return $next($request);
    }
}
