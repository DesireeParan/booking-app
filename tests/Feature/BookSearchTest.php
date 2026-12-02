<?php

use App\Models\Book;
use App\Models\User;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

const BOOKS_SEARCH_QUERY = /** @lang GraphQL */ '
    query ($search: String) {
        books(search: $search) {
            data {
                title
            }
        }
    }
';

test('the books query searches the title ignoring case, so hobbit finds The HOBBIT', function () {
    Book::factory()->create(['title' => 'The HOBBIT']);
    Book::factory()->create(['title' => 'Dune']);

    $this->actingAs(User::factory()->create())
        ->graphQL(BOOKS_SEARCH_QUERY, ['search' => 'hobbit'])
        ->assertGraphQLErrorFree()
        ->assertJsonCount(1, 'data.books.data')
        ->assertJsonPath('data.books.data.0.title', 'The HOBBIT');
});

test('the books query also searches the description, as the catalogue page does', function () {
    Book::factory()->create([
        'title' => 'Unrelated Title',
        'description' => ['en' => 'A tale of dragons', 'fil' => 'Kuwento tungkol sa kalabaw'],
    ]);
    Book::factory()->create([
        'title' => 'Another Book',
        'description' => ['en' => 'A tale of robots', 'fil' => 'Kuwento tungkol sa makina'],
    ]);

    $this->actingAs(User::factory()->create())
        ->graphQL(BOOKS_SEARCH_QUERY, ['search' => 'DRAGONS'])
        ->assertGraphQLErrorFree()
        ->assertJsonCount(1, 'data.books.data')
        ->assertJsonPath('data.books.data.0.title', 'Unrelated Title');
});

test('the books query without a search term lists every book', function () {
    Book::factory()->count(3)->create();

    $this->actingAs(User::factory()->create())
        ->graphQL(BOOKS_SEARCH_QUERY)
        ->assertGraphQLErrorFree()
        ->assertJsonCount(3, 'data.books.data');
});

test('the books query finds nothing when nothing matches', function () {
    Book::factory()->create(['title' => 'Dune']);

    $this->actingAs(User::factory()->create())
        ->graphQL(BOOKS_SEARCH_QUERY, ['search' => 'zzzz'])
        ->assertGraphQLErrorFree()
        ->assertJsonCount(0, 'data.books.data');
});

test('the books query refuses a search term over 100 characters, as the catalogue page does', function () {
    $this->actingAs(User::factory()->create())
        ->graphQL(BOOKS_SEARCH_QUERY, ['search' => str_repeat('a', 101)])
        ->assertGraphQLValidationKeys(['search']);
});

test('the catalogue page and the books query agree on which books match', function () {
    Book::factory()->create(['title' => 'The HOBBIT', 'description' => ['en' => 'Hobbits and rings']]);
    Book::factory()->create(['title' => 'Dune', 'description' => ['en' => 'A desert planet and a hobbit cameo']]);
    Book::factory()->create(['title' => 'Emma', 'description' => ['en' => 'Manners']]);

    $member = User::factory()->create();

    $page = collect($this->actingAs($member)
        ->get(route('books.index', ['search' => 'hobbit']))
        ->viewData('page')['props']['books']['data'])->pluck('title')->sort()->values()->all();

    $graphQl = $this->actingAs($member)
        ->graphQL(BOOKS_SEARCH_QUERY, ['search' => 'hobbit'])
        ->json('data.books.data.*.title');

    expect($page)->toBe(['Dune', 'The HOBBIT'])
        ->and(collect($graphQl)->sort()->values()->all())->toBe($page);
});

test('search uses ilike on postgres and like on drivers that have no ilike', function (string $connection, string $expectedOperator) {
    // Only builds the SQL. Neither connection is opened by this.
    $sql = (new Book)->setConnection($connection)->newQuery()->search('x')->toSql();

    expect($sql)->toMatch("/\"title\"(::text)? {$expectedOperator} \\?/");
})->with([
    'postgres' => ['pgsql', 'ilike'],
    'sqlite' => ['sqlite', 'like'],
]);
