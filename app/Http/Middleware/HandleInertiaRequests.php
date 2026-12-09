<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'locale' => app()->getLocale(),
            'translations' => fn (): array => $this->translations(),
            'auth' => [
                'user' => $request->user(),
            ],
            'flash' => [
                'success' => fn (): ?string => $request->session()->get('success'),
            ],
        ];
    }

    /**
     * The interface lines for the language this request is running in.
     *
     * The components look every string up by its English sentence, so this is
     * what keeps user-facing text out of the components themselves.
     *
     * Only the `ui` group is sent. The JSON files beside it hold the
     * notification and email copy, which the server renders and the browser
     * has no use for; keeping them back means a public page carries the
     * interface text alone.
     *
     * @return array<string, string>
     */
    private function translations(): array
    {
        $lines = trans('ui');

        return is_array($lines) ? $lines : [];
    }
}
