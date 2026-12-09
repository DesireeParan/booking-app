<?php

namespace App\Http\Controllers;

use App\Enums\Locale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LocaleController extends Controller
{
    /**
     * Remember the language a visitor picked and send them back.
     *
     * A guest has no account to save the choice on, so it is kept in the
     * session, which is where SetLocale already looks for it. Only a
     * supported locale is stored; anything else fails validation.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string', Rule::enum(Locale::class)],
        ]);

        $request->session()->put('locale', $validated['locale']);

        return back();
    }
}
