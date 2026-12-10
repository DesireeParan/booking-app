<?php

use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

test('a visitor who is not signed in cannot list loans', function () {
    Loan::factory()->create();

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

test('myLoans returns only the loans of the member who asked', function () {
    $member = User::factory()->create();
    $otherMember = User::factory()->create();

    $mine = BookCopy::factory()->for(Book::factory()->create(['title' => 'My Own Book']))->create();
    $theirs = BookCopy::factory()->for(Book::factory()->create(['title' => 'Somebody Else Book']))->create();

    Loan::factory()->for($member)->for($mine, 'bookCopy')->active()->create();
    Loan::factory()->for($otherMember)->for($theirs, 'bookCopy')->active()->create();

    $this->actingAs($member)
        ->graphQL(/** @lang GraphQL */ '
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
        ')
        ->assertJson([
            'data' => [
                'myLoans' => [
                    'data' => [
                        ['bookCopy' => ['book' => ['title' => 'My Own Book']]],
                    ],
                ],
            ],
        ])
        ->assertJsonCount(1, 'data.myLoans.data');
});

test('a visitor who is not signed in cannot list reservations', function () {
    Reservation::factory()->create();

    $this->graphQL(/** @lang GraphQL */ '
        {
            myReservations {
                data {
                    id
                }
            }
        }
    ')->assertGraphQLErrorMessage('Unauthenticated.');
});

test('myReservations numbers the member place in the queue', function () {
    $book = Book::factory()->create();

    Reservation::factory()->for(User::factory()->create())->for($book)->waiting()->create();

    $second = Reservation::factory()->for(User::factory()->create())->for($book)->waiting()->create();

    $this->actingAs($second->user)
        ->graphQL(/** @lang GraphQL */ '
            {
                myReservations {
                    data {
                        queue_position
                    }
                }
            }
        ')
        ->assertJson([
            'data' => [
                'myReservations' => [
                    'data' => [
                        ['queue_position' => 2],
                    ],
                ],
            ],
        ]);
});
