<?php

use App\Models\Author;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Category;
use App\Models\User;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

test('a guest may read the public fields of a book', function () {
    $book = Book::factory()
        ->for(Category::factory())
        ->create(['title' => 'Florante at Laura', 'published_year' => 1838]);
    $book->authors()->attach(Author::factory()->create(['name' => 'Francisco Balagtas']));
    BookCopy::factory()->count(2)->for($book)->available()->create();
    BookCopy::factory()->for($book)->onLoan()->create();

    $this->graphQL(/** @lang GraphQL */ '
        {
            books {
                data {
                    title
                    published_year
                    authors { name }
                    category { name }
                    copies_count
                    available_copies_count
                }
            }
        }
    ')
        ->assertJsonPath('data.books.data.0.title', 'Florante at Laura')
        ->assertJsonPath('data.books.data.0.authors.0.name', 'Francisco Balagtas')
        ->assertJsonPath('data.books.data.0.copies_count', 3)
        ->assertJsonPath('data.books.data.0.available_copies_count', 2);
});

test('a guest may read a single book', function () {
    $book = Book::factory()->create(['title' => 'Noli Me Tangere']);

    $this->graphQL(/** @lang GraphQL */ '
        query ($id: ID!) {
            book(id: $id) { title }
        }
    ', ['id' => (string) $book->id])
        ->assertJsonPath('data.book.title', 'Noli Me Tangere');
});

test('a guest asking a book for its copies is refused', function () {
    $book = Book::factory()->create();
    BookCopy::factory()->for($book)->available()->create(['barcode' => 'ZZGQL7001']);

    $response = $this->graphQL(/** @lang GraphQL */ '
        {
            books {
                data {
                    copies { barcode }
                }
            }
        }
    ');

    $response->assertGraphQLErrorMessage('Unauthenticated.');

    // The refusal must also mean the barcode never reached the wire.
    expect($response->getContent())->not->toContain('ZZGQL7001');
});

test('a guest asking a book for its copies through the single book query is refused', function () {
    $book = Book::factory()->create();
    BookCopy::factory()->for($book)->available()->create(['barcode' => 'ZZGQL7002']);

    $response = $this->graphQL(/** @lang GraphQL */ '
        query ($id: ID!) {
            book(id: $id) { copies { barcode } }
        }
    ', ['id' => (string) $book->id]);

    $response->assertGraphQLErrorMessage('Unauthenticated.');

    expect($response->getContent())->not->toContain('ZZGQL7002');
});

test('a guest query for a gated field is rejected', function (string $query) {
    $this->graphQL($query)->assertGraphQLErrorMessage('Unauthenticated.');
})->with([
    'a single user' => /** @lang GraphQL */ '{ user(id: 1) { name email } }',
    'the user list' => /** @lang GraphQL */ '{ users { data { name email } } }',
    'my loans' => /** @lang GraphQL */ '{ myLoans { data { due_at } } }',
    'my reservations' => /** @lang GraphQL */ '{ myReservations { data { status } } }',
]);

test('a guest cannot read a member name or email through the user queries', function () {
    User::factory()->create(['name' => 'Zenaida Member', 'email' => 'zenaida@example.test']);

    $listing = $this->graphQL(/** @lang GraphQL */ '{ users { data { name email } } }');

    expect($listing->getContent())
        ->not->toContain('Zenaida Member')
        ->not->toContain('zenaida@example.test');
});

test('a guest cannot reach a mutation', function () {
    $book = Book::factory()->create();

    $this->graphQL(/** @lang GraphQL */ '
        mutation ($bookId: ID!) {
            reserveBook(bookId: $bookId) { id }
        }
    ', ['bookId' => (string) $book->id])
        ->assertGraphQLErrorMessage('Unauthenticated.');
});

test('a signed-in member may still read copies and barcodes', function () {
    $book = Book::factory()->create();
    BookCopy::factory()->for($book)->available()->create(['barcode' => 'ZZGQL7003']);

    $this->actingAs(User::factory()->create())
        ->graphQL(/** @lang GraphQL */ '
            {
                books {
                    data {
                        copies { barcode status }
                    }
                }
            }
        ')
        ->assertJsonPath('data.books.data.0.copies.0.barcode', 'ZZGQL7003');
});

test('a signed-in member may still read the availability counts', function () {
    $book = Book::factory()->create();
    BookCopy::factory()->count(2)->for($book)->available()->create();

    $this->actingAs(User::factory()->create())
        ->graphQL(/** @lang GraphQL */ '
            {
                books {
                    data { copies_count available_copies_count }
                }
            }
        ')
        ->assertJsonPath('data.books.data.0.available_copies_count', 2);
});
