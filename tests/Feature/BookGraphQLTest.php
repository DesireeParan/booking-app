<?php

use App\Models\Author;
use App\Models\Book;
use App\Models\User;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

test('a visitor who is not signed in can list books', function () {
    // The catalogue query is public. Which fields a guest may read of each
    // book, and which are refused, is asserted in PublicGraphQLTest.
    Book::factory()->create(['title' => 'Florante at Laura']);

    $this->graphQL(/** @lang GraphQL */ '
        {
            books {
                data {
                    id
                    title
                }
            }
        }
    ')->assertJsonPath('data.books.data.0.title', 'Florante at Laura');
});

test('a signed in member can list books with their authors', function () {
    $book = Book::factory()->create(['title' => 'Florante at Laura']);
    $book->authors()->attach(Author::factory()->create(['name' => 'Francisco Balagtas']));

    $this->actingAs(User::factory()->create())
        ->graphQL(/** @lang GraphQL */ '
            {
                books {
                    data {
                        title
                        authors {
                            name
                        }
                    }
                }
            }
        ')
        ->assertJson([
            'data' => [
                'books' => [
                    'data' => [
                        [
                            'title' => 'Florante at Laura',
                            'authors' => [
                                ['name' => 'Francisco Balagtas'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
});
