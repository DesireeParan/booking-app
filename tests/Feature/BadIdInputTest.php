<?php

use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\User;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

// Ids the database cannot take as a bigint: letters, and a number too big for
// one. PostgreSQL raises an error for either, which would be a 500.
dataset('bad ids', [
    'letters' => 'abc',
    'too large for a bigint' => '99999999999999999999',
]);

test('a book page for an id that is not a number is a 404', function (string $id) {
    $this->actingAs(User::factory()->create())
        ->get("/books/{$id}")
        ->assertNotFound();
})->with('bad ids');

test('the catalogue refuses a category that is not a number with a validation error', function (string $id) {
    $this->actingAs(User::factory()->create())
        ->get(route('books.index', ['category' => $id]))
        ->assertSessionHasErrors('category');
})->with('bad ids');

test('the desk refuses a member id that is not a number with a validation error', function (string $id) {
    $copy = BookCopy::factory()->available()->create();

    $this->actingAs(User::factory()->librarian()->create())
        ->post('/desk/loans', ['barcode' => $copy->barcode, 'member_id' => $id])
        ->assertSessionHasErrors('member_id');

    expect(Loan::query()->count())->toBe(0);
})->with('bad ids');

test('borrowBook refuses ids that are not numbers with a validation error', function (string $id) {
    $copy = BookCopy::factory()->available()->create();
    $member = User::factory()->create();

    $librarian = User::factory()->librarian()->create();

    $this->actingAs($librarian)
        ->graphQL(/** @lang GraphQL */ '
            mutation ($copyId: ID!, $memberId: ID!) {
                borrowBook(copyId: $copyId, memberId: $memberId) {
                    id
                }
            }
        ', ['copyId' => $copy->id, 'memberId' => $id])
        ->assertGraphQLValidationKeys(['memberId']);

    $this->actingAs($librarian)
        ->graphQL(/** @lang GraphQL */ '
            mutation ($copyId: ID!, $memberId: ID!) {
                borrowBook(copyId: $copyId, memberId: $memberId) {
                    id
                }
            }
        ', ['copyId' => $id, 'memberId' => $member->id])
        ->assertGraphQLValidationKeys(['copyId']);

    expect(Loan::query()->count())->toBe(0);
})->with('bad ids');

test('the book and user queries refuse an id that is not a number with a validation error', function (string $id) {
    $this->actingAs(User::factory()->create())
        ->graphQL(/** @lang GraphQL */ '
            query ($id: ID!) {
                book(id: $id) {
                    id
                }
            }
        ', ['id' => $id])
        ->assertGraphQLValidationKeys(['id']);

    $this->actingAs(User::factory()->create())
        ->graphQL(/** @lang GraphQL */ '
            query ($id: ID) {
                user(id: $id) {
                    id
                }
            }
        ', ['id' => $id])
        ->assertGraphQLValidationKeys(['id']);
})->with('bad ids');

test('renewLoan refuses an id that is not a number with a validation error and writes nothing', function (string $id) {
    $loan = Loan::factory()->create();

    $this->actingAs($loan->user)
        ->graphQL(/** @lang GraphQL */ '
            mutation ($loanId: ID!) {
                renewLoan(loanId: $loanId) {
                    id
                }
            }
        ', ['loanId' => $id])
        ->assertGraphQLValidationKeys(['loanId']);

    expect($loan->fresh()->renewals)->toBe(0);
})->with('bad ids');
