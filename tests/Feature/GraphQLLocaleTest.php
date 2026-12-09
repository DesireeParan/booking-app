<?php

use App\Models\Book;
use App\Models\Category;
use App\Models\User;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

const LOCALE_BOOKS_QUERY = /** @lang GraphQL */ '
    query ($search: String) {
        books(search: $search) {
            data {
                title
                description
                category {
                    name
                }
            }
        }
    }
';

test('books(search:) searches the description in the member own language, as the catalogue page does', function (string $locale, string $word, string $expectedTitle) {
    // Each word exists in one language's text and nowhere in the other's, so a
    // search can only find the book through the member's own language.
    Book::factory()->create([
        'title' => 'Unrelated Title',
        'description' => ['en' => 'A tale of dragons', 'fil' => 'Kuwento tungkol sa kalabaw'],
    ]);
    Book::factory()->create([
        'title' => 'Another Book',
        'description' => ['en' => 'A tale of robots', 'fil' => 'Kuwento tungkol sa makina'],
    ]);

    $response = $this->actingAs(User::factory()->create(['locale' => $locale]))
        ->graphQL(LOCALE_BOOKS_QUERY, ['search' => $word])
        ->assertGraphQLErrorFree();

    if ($expectedTitle === '') {
        $response->assertJsonCount(0, 'data.books.data');
    } else {
        $response->assertJsonCount(1, 'data.books.data')
            ->assertJsonPath('data.books.data.0.title', $expectedTitle);
    }
})->with([
    'a Filipino member finds a Filipino word' => ['fil', 'kalabaw', 'Unrelated Title'],
    'an English member does not find a Filipino word' => ['en', 'kalabaw', ''],
    'an English member finds an English word' => ['en', 'dragons', 'Unrelated Title'],
    'a Filipino member does not find an English word' => ['fil', 'dragons', ''],
]);

test('Book.description and Category.name come back in the member own language', function (string $locale, string $expectedDescription, string $expectedCategory) {
    Book::factory()->for(Category::factory()->create(['name' => ['en' => 'History', 'fil' => 'Kasaysayan']]))->create([
        'description' => ['en' => 'A tale of dragons', 'fil' => 'Kuwento tungkol sa kalabaw'],
    ]);

    $this->actingAs(User::factory()->create(['locale' => $locale]))
        ->graphQL(LOCALE_BOOKS_QUERY)
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.books.data.0.description', $expectedDescription)
        ->assertJsonPath('data.books.data.0.category.name', $expectedCategory);
})->with([
    'a Filipino member' => ['fil', 'Kuwento tungkol sa kalabaw', 'Kasaysayan'],
    'an English member' => ['en', 'A tale of dragons', 'History'],
]);

test('a guest reaches the public books query, not crashed by the locale middleware', function () {
    // The GraphQL route has no session, so the locale middleware must not
    // assume one exists. Guests have no saved locale to read, so they get
    // the application default rather than an error.
    Book::factory()->create([
        'title' => 'Dune',
        'description' => ['en' => 'A tale of dragons', 'fil' => 'Kuwento tungkol sa kalabaw'],
    ]);

    $this->graphQL(LOCALE_BOOKS_QUERY)
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.books.data.0.description', 'A tale of dragons');
});

test('a guest is refused by the guard on a gated query, not crashed by the locale middleware', function () {
    // The same middleware path, but on a query that does need a caller: the
    // refusal must be the guard's, not a crash reading a session that the
    // GraphQL route does not have.
    $this->graphQL(/** @lang GraphQL */ '
        {
            myLoans {
                data {
                    id
                }
            }
        }
    ')->assertGraphQLErrorMessage('Unauthenticated.');
});
