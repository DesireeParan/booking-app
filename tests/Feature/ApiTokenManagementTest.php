<?php

use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The secret half of a plain-text token, which is what gets hashed.
 */
function secretOf(string $plainTextToken): string
{
    return explode('|', $plainTextToken, 2)[1];
}

test('a guest is sent to log in instead of seeing the token page', function () {
    $this->get(route('settings.tokens.index'))->assertRedirect(route('login'));
    $this->post(route('settings.tokens.store'), ['name' => 'x'])->assertRedirect(route('login'));
});

test('the page lists only the member own tokens, with only name, last used and created', function () {
    $member = User::factory()->create();
    $member->createToken('Laptop');
    User::factory()->create()->createToken('Somebody Else Token');

    $this->actingAs($member)
        ->get(route('settings.tokens.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Tokens')
            ->where('newToken', null)
            ->has('tokens', 1, fn (Assert $token) => $token
                ->where('name', 'Laptop')
                ->where('last_used_at', null)
                ->has('id')
                ->has('created_at')));
});

test('the help text is shown in the member saved language', function (string $locale) {
    $member = User::factory()->create(['locale' => $locale]);

    $this->actingAs($member)
        ->get(route('settings.tokens.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('help.purpose', __('API tokens let other programs, such as GraphiQL, use your account without your password. Create a separate token for each tool, and revoke it when you no longer need it.', [], $locale))
            ->where('help.graphiql', __('To use a token in GraphiQL, open the Headers panel at the bottom of the editor and add the Authorization header below, replacing YOUR_TOKEN with the token you copied.', [], $locale)));
})->with(['en', 'fil']);

test('the Filipino help text is actually translated', function () {
    $this->actingAs(User::factory()->create(['locale' => 'fil']))
        ->get(route('settings.tokens.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('help.purpose', fn (string $text): bool => str_starts_with($text, 'Hinahayaan')));
});

test('creating a token shows the plain value once and stores only its hash', function () {
    $member = User::factory()->create();

    $response = $this->actingAs($member)
        ->post(route('settings.tokens.store'), ['name' => 'GraphiQL'])
        ->assertOk();

    $plain = $response->viewData('page')['props']['newToken'];

    expect($plain)->toBeString()->toContain('|');

    // The browser's saved page history must not keep the value in the clear.
    expect($response->viewData('page')['encryptHistory'])->toBeTrue();

    $row = PersonalAccessToken::query()->sole();

    expect($row->name)->toBe('GraphiQL')
        ->and($row->tokenable_id)->toBe($member->id)
        ->and($row->token)->toBe(hash('sha256', secretOf($plain)))
        ->and($row->token)->not->toContain(secretOf($plain))
        ->and(json_encode($row->getAttributes()))->not->toContain(secretOf($plain));

    // Asking for the page again never shows it.
    $this->actingAs($member)
        ->get(route('settings.tokens.index'))
        ->assertInertia(fn (Assert $page) => $page->where('newToken', null)->has('tokens', 1));

    expect(json_encode($this->get(route('settings.tokens.index'))->viewData('page')))
        ->not->toContain(secretOf($plain));
});

test('the plain value is not written to the database, the session or the log', function () {
    $member = User::factory()->create();
    $logged = [];

    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.json_encode($event->context);
    });
    DB::enableQueryLog();

    $plain = $this->actingAs($member)
        ->post(route('settings.tokens.store'), ['name' => 'Quiet'])
        ->viewData('page')['props']['newToken'];

    $secret = secretOf($plain);

    expect(json_encode(DB::getQueryLog()))->not->toContain($secret)
        ->and(json_encode(session()->all()))->not->toContain($secret)
        ->and(implode("\n", $logged))->not->toContain($secret);
});

test('a token must have a name', function (array $input) {
    $this->actingAs(User::factory()->create())
        ->post(route('settings.tokens.store'), $input)
        ->assertSessionHasErrors('name');

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with([
    'missing' => [[]],
    'empty' => [['name' => '']],
    'too long' => [['name' => str_repeat('a', 101)]],
]);

test('a member can revoke their own token, which deletes the row', function () {
    $member = User::factory()->create();
    $token = $member->createToken('Old')->accessToken;
    $member->createToken('Keep');

    $this->actingAs($member)
        ->delete(route('settings.tokens.destroy', $token->id))
        ->assertRedirect(route('settings.tokens.index'))
        ->assertSessionHas('success');

    expect(PersonalAccessToken::query()->whereKey($token->id)->exists())->toBeFalse()
        ->and($member->tokens()->pluck('name')->all())->toBe(['Keep']);
});

test('a member cannot revoke another member token', function () {
    $owner = User::factory()->create();
    $token = $owner->createToken('Owners')->accessToken;

    $this->actingAs(User::factory()->create())
        ->delete(route('settings.tokens.destroy', $token->id))
        ->assertForbidden();

    expect(PersonalAccessToken::query()->whereKey($token->id)->exists())->toBeTrue();
});

test('staff cannot revoke a member token through this page either', function () {
    $token = User::factory()->create()->createToken('Members')->accessToken;

    $this->actingAs(User::factory()->librarian()->create())
        ->delete(route('settings.tokens.destroy', $token->id))
        ->assertForbidden();

    expect(PersonalAccessToken::query()->whereKey($token->id)->exists())->toBeTrue();
});

test('revoking a token that does not exist, or an id that is not a number, is a 404', function (string $id) {
    $this->actingAs(User::factory()->create())
        ->delete(route('settings.tokens.destroy', $id))
        ->assertNotFound();
})->with([
    'unknown id' => ['999999'],
    'not a number' => ['abc'],
    'too many digits' => ['99999999999999999999'],
]);
