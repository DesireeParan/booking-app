<?php

use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Reservation;
use App\Models\User;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

test('a copy status can be selected through GraphQL', function (CopyStatus $status) {
    $member = User::factory()->create();
    $book = Book::factory()->create();
    BookCopy::factory()->for($book)->create(['status' => $status]);

    $this->actingAs($member)
        ->graphQL(/** @lang GraphQL */ '
            query ($id: ID!) {
                book(id: $id) {
                    copies {
                        status
                    }
                }
            }
        ', ['id' => $book->id])
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.book.copies.0.status', $status->name);
})->with(CopyStatus::cases());

test('a reservation status can be selected through GraphQL', function (ReservationStatus $status) {
    $member = User::factory()->create();
    Reservation::factory()->for($member)->create(['status' => $status]);

    $this->actingAs($member)
        ->graphQL(/** @lang GraphQL */ '
            {
                myReservations {
                    data {
                        status
                    }
                }
            }
        ')
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.myReservations.data.0.status', $status->name);
})->with(ReservationStatus::cases());

test('the GraphQL enums list exactly the cases of the PHP enums', function (string $graphQlType, string $enum) {
    $values = $this->graphQL(/** @lang GraphQL */ '
        query ($name: String!) {
            __type(name: $name) {
                enumValues {
                    name
                }
            }
        }
    ', ['name' => $graphQlType])
        ->assertGraphQLErrorFree()
        ->json('data.__type.enumValues.*.name');

    expect($values)->toEqualCanonicalizing(array_column($enum::cases(), 'name'));
})->with([
    'CopyStatus' => ['CopyStatus', CopyStatus::class],
    'ReservationStatus' => ['ReservationStatus', ReservationStatus::class],
]);
