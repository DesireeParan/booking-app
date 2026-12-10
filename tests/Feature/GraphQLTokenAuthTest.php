<?php

use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

const TOKEN_MY_LOANS_QUERY = /** @lang GraphQL */ '
    {
        myLoans {
            data {
                bookCopy {
                    book {
                        title
                    }
                }
            }
        }
    }
';

const TOKEN_BOOKS_QUERY = /** @lang GraphQL */ '
    query ($search: String) {
        books(search: $search) {
            data {
                title
            }
        }
    }
';

/**
 * A query that is gated, used by the tests that check a request is refused.
 *
 * The books query is public, so it answers a caller with no credentials and
 * cannot show that a bad token was rejected. This one needs a signed-in
 * caller, so a refusal here is a refusal of the credentials.
 */
const TOKEN_GATED_QUERY = /** @lang GraphQL */ '
    {
        myLoans {
            data {
                id
            }
        }
    }
';

/**
 * Within one test the app, and so the cached guards, outlive each request.
 * A real second request starts with none, so a test that sends two requests
 * with different credentials has to forget them in between.
 */
function startNextRequest(): void
{
    app('auth')->forgetGuards();
}

function lend(User $member, string $title): void
{
    $copy = BookCopy::factory()->for(Book::factory()->create(['title' => $title]))->create();

    Loan::factory()->for($member)->for($copy, 'bookCopy')->active()->create();
}

test('a valid bearer token is accepted, and its use is recorded', function () {
    $member = User::factory()->create();
    Book::factory()->create(['title' => 'Dune']);
    $plain = $member->createToken('GraphiQL')->plainTextToken;

    expect($member->tokens()->sole()->last_used_at)->toBeNull();

    $this->withToken($plain)
        ->graphQL(TOKEN_BOOKS_QUERY)
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.books.data.0.title', 'Dune');

    expect($member->tokens()->sole()->last_used_at)->not->toBeNull();
});

test('myLoans with a member token returns that member loans and never another member loans', function () {
    $member = User::factory()->create();
    $other = User::factory()->create();

    lend($member, 'My Own Book');
    lend($other, 'Somebody Else Book');

    $this->withToken($member->createToken('mine')->plainTextToken)
        ->graphQL(TOKEN_MY_LOANS_QUERY)
        ->assertGraphQLErrorFree()
        ->assertJsonCount(1, 'data.myLoans.data')
        ->assertJsonPath('data.myLoans.data.0.bookCopy.book.title', 'My Own Book');

    startNextRequest();

    $this->withToken($other->createToken('theirs')->plainTextToken)
        ->graphQL(TOKEN_MY_LOANS_QUERY)
        ->assertGraphQLErrorFree()
        ->assertJsonCount(1, 'data.myLoans.data')
        ->assertJsonPath('data.myLoans.data.0.bookCopy.book.title', 'Somebody Else Book');
});

test('a request with no token is refused, and the error names both guards', function () {
    Book::factory()->create();

    $this->graphQL(TOKEN_GATED_QUERY)
        ->assertGraphQLErrorMessage('Unauthenticated.')
        ->assertJsonPath('errors.0.extensions.guards', ['sanctum', 'web']);
});

test('a request with a token that does not exist is refused', function (string $header) {
    Book::factory()->create();

    $this->withToken($header)
        ->graphQL(TOKEN_GATED_QUERY)
        ->assertGraphQLErrorMessage('Unauthenticated.');
})->with([
    'unknown id and secret' => ['999999|'.'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0'],
    'not in the id|secret form' => ['not-a-token'],
]);

test('a token with the wrong secret is refused even when its id is real', function () {
    $member = User::factory()->create();
    $token = $member->createToken('real');

    $forged = $token->accessToken->id.'|'.str_repeat('x', 40);

    $this->withToken($forged)
        ->graphQL(TOKEN_GATED_QUERY)
        ->assertGraphQLErrorMessage('Unauthenticated.');
});

test('a token stops working once it is revoked from the settings page', function () {
    $member = User::factory()->create();
    Book::factory()->create();

    $plain = $this->actingAs($member)
        ->post(route('settings.tokens.store'), ['name' => 'Short lived'])
        ->viewData('page')['props']['newToken'];

    startNextRequest();
    $this->withToken($plain)->graphQL(TOKEN_BOOKS_QUERY)->assertGraphQLErrorFree();

    $id = PersonalAccessToken::query()->sole()->id;

    startNextRequest();
    $this->actingAs($member)->delete(route('settings.tokens.destroy', $id))->assertRedirect();

    // Sign the browser session out of the test client, so only the token is left to try.
    startNextRequest();
    $this->app['auth']->guard('web')->logout();

    $this->withToken($plain)
        ->graphQL(TOKEN_GATED_QUERY)
        ->assertGraphQLErrorMessage('Unauthenticated.');
});

test('token requests use the locale saved on the member who owns the token', function (string $locale, string $word, int $expectedCount) {
    Book::factory()->create([
        'title' => 'Unrelated Title',
        'description' => ['en' => 'A tale of dragons', 'fil' => 'Kuwento tungkol sa kalabaw'],
    ]);

    $plain = User::factory()->create(['locale' => $locale])->createToken('locale')->plainTextToken;

    $this->withToken($plain)
        ->graphQL(TOKEN_BOOKS_QUERY, ['search' => $word])
        ->assertGraphQLErrorFree()
        ->assertJsonCount($expectedCount, 'data.books.data');
})->with([
    'a Filipino token finds a Filipino word' => ['fil', 'kalabaw', 1],
    'an English token does not find a Filipino word' => ['en', 'kalabaw', 0],
    'an English token finds an English word' => ['en', 'dragons', 1],
    'a Filipino token does not find an English word' => ['fil', 'dragons', 0],
]);
