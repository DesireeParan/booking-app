<?php

declare(strict_types=1);
use App\Http\Middleware\SetLocale;
use Nuwave\Lighthouse\Http\Middleware\AcceptJson;
use Nuwave\Lighthouse\Http\Middleware\AttemptAuthentication;

/*
|--------------------------------------------------------------------------
| Lighthouse overrides
|--------------------------------------------------------------------------
|
| Only the settings this application changes are listed. Everything else
| comes from the package defaults (vendor/nuwave/lighthouse/src/lighthouse.php),
| which Laravel merges underneath this file. `route` is listed in full
| because a nested list such as `middleware` is replaced, not appended to.
|
*/

return [
    // `@guard` and the AttemptAuthentication middleware try these in order and
    // use the first that has a user. `sanctum` accepts a bearer token; `web`
    // accepts the session, so session sign-in keeps working if /graphql ever
    // gets session middleware. When neither matches, the error lists both.
    'guards' => ['sanctum', 'web'],

    'route' => [
        'uri' => '/graphql',

        'name' => 'graphql',

        'middleware' => [
            AcceptJson::class,

            AttemptAuthentication::class,

            // The web routes get this from the `web` group, which GraphQL does
            // not pass through. It must stay after AttemptAuthentication: that
            // is what makes the token's member the request's user, so a token
            // request would otherwise be read as a guest and get English.
            SetLocale::class,
        ],
    ],
];
