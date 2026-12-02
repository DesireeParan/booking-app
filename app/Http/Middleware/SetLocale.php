<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    /**
     * Put the request into the right language before anything else runs.
     *
     * A logged-in user carries their own saved locale. A guest may have picked
     * one earlier in the session. Anything else falls back to the application
     * default, and an unknown value is ignored rather than trusted.
     *
     * The GraphQL endpoint runs this too, but it has no session, so a guest
     * there can only get the application default.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        App::setLocale($this->resolveLocale($request));

        return $next($request);
    }

    /**
     * Work out which of the supported locales this request should use.
     */
    private function resolveLocale(Request $request): string
    {
        $preferred = $request->user()?->preferredLocale()
            ?? ($request->hasSession() ? $request->session()->get('locale') : null);

        if (is_string($preferred) && Locale::tryFrom($preferred) instanceof Locale) {
            return $preferred;
        }

        return config('app.locale');
    }
}
