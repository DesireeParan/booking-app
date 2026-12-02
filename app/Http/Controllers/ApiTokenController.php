<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreApiTokenRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

class ApiTokenController extends Controller
{
    /**
     * List the API tokens belonging to the member making the request.
     */
    public function index(Request $request): Response
    {
        return $this->page($request);
    }

    /**
     * Issue a new token and show its plain-text value, this once.
     *
     * The page is rendered by this response rather than redirected to. A
     * redirect would have to carry the value in the session, and the session
     * is stored. Only the hash of the token is ever written to the database,
     * so after this response the value cannot be shown again by anyone.
     */
    public function store(StoreApiTokenRequest $request): Response
    {
        $newToken = $request->user()->createToken($request->validated('name'));

        // Keep the value out of the browser's saved page history as well.
        Inertia::encryptHistory();

        return $this->page($request, $newToken->plainTextToken);
    }

    /**
     * Revoke one of the member's tokens by deleting its row.
     *
     * The token is looked up by id alone so that a token belonging to someone
     * else is refused with 403 by the policy. The delete itself is scoped to
     * the member's own tokens as a second check.
     */
    public function destroy(Request $request, int $token): RedirectResponse
    {
        $personalAccessToken = PersonalAccessToken::query()->findOrFail($token);

        Gate::authorize('delete', $personalAccessToken);

        $request->user()->tokens()->whereKey($personalAccessToken->getKey())->delete();

        return to_route('settings.tokens.index')->with('success', __('Token revoked.'));
    }

    /**
     * Render the token page for the member making the request.
     *
     * Every row comes from $request->user()->tokens(). The hash is never
     * selected into the response, only what a member needs to tell tokens apart.
     */
    private function page(Request $request, ?string $newToken = null): Response
    {
        $tokens = $request->user()
            ->tokens()
            ->latest()
            ->latest('id')
            ->get(['id', 'name', 'last_used_at', 'created_at'])
            ->map(fn (PersonalAccessToken $token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
            ]);

        return Inertia::render('settings/Tokens', [
            'tokens' => $tokens,
            'newToken' => $newToken,
            'help' => [
                'purpose' => __('API tokens let other programs, such as GraphiQL, use your account without your password. Create a separate token for each tool, and revoke it when you no longer need it.'),
                'graphiql' => __('To use a token in GraphiQL, open the Headers panel at the bottom of the editor and add the Authorization header below, replacing YOUR_TOKEN with the token you copied.'),
            ],
        ]);
    }
}
