<?php

use App\Enums\CopyStatus;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\User;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

test('the check-out form needs a barcode and a member', function () {
    $this->actingAs(User::factory()->librarian()->create())
        ->post('/desk/loans', [])
        ->assertSessionHasErrors([
            'barcode' => 'The barcode field is required.',
            'member_id' => 'The member id field is required.',
        ]);
});

test('the check-out form rejects a barcode that is not in the catalogue', function () {
    $this->actingAs(User::factory()->librarian()->create())
        ->post('/desk/loans', ['barcode' => 'no-such-barcode', 'member_id' => User::factory()->create()->id])
        ->assertSessionHasErrors(['barcode' => 'The selected barcode is invalid.']);

    expect(Loan::query()->count())->toBe(0);
});

test('the check-out form rejects a member who does not exist', function () {
    $copy = BookCopy::factory()->available()->create();

    $this->actingAs(User::factory()->librarian()->create())
        ->post('/desk/loans', ['barcode' => $copy->barcode, 'member_id' => 999999])
        ->assertSessionHasErrors(['member_id' => 'The selected member id is invalid.']);

    expect(Loan::query()->count())->toBe(0);
});

test('a refusal about the copy comes back as an error on the barcode field', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->onLoan()->create();

    $this->actingAs(User::factory()->librarian()->create())
        ->post('/desk/loans', ['barcode' => $copy->barcode, 'member_id' => $member->id])
        ->assertSessionHasErrors(['barcode' => 'This copy is not available to borrow.'])
        ->assertSessionDoesntHaveErrors('member_id')
        ->assertSessionMissing('success');

    expect(Loan::query()->count())->toBe(0);
});

test('a refusal about the member comes back as an error on the member field', function () {
    $member = User::factory()->create();
    Fine::factory()->for(Loan::factory()->for($member)->returned())->unpaid()->create();
    $copy = BookCopy::factory()->available()->create();

    $this->actingAs(User::factory()->librarian()->create())
        ->post('/desk/loans', ['barcode' => $copy->barcode, 'member_id' => $member->id])
        ->assertSessionHasErrors(['member_id' => 'You have an unpaid fine. Please pay it before borrowing another book.'])
        ->assertSessionDoesntHaveErrors('barcode');

    expect($copy->fresh()->status)->toBe(CopyStatus::Available);
});

test('the refusal shown on the form is in the language of the member', function () {
    $member = User::factory()->filipino()->create();
    $copy = BookCopy::factory()->onLoan()->create();

    $this->actingAs(User::factory()->librarian()->create())
        ->post('/desk/loans', ['barcode' => $copy->barcode, 'member_id' => $member->id])
        ->assertSessionHasErrors(['barcode' => 'Hindi maaaring hiramin ang kopyang ito sa ngayon.']);
});

test('the borrowBook mutation passes the rules refusal message on to the client', function () {
    $member = User::factory()->filipino()->create();
    $copy = BookCopy::factory()->onLoan()->create();

    $this->actingAs(User::factory()->librarian()->create())
        ->graphQL(/** @lang GraphQL */ '
            mutation ($copyId: ID!, $memberId: ID!) {
                borrowBook(copyId: $copyId, memberId: $memberId) {
                    id
                }
            }
        ', ['copyId' => $copy->id, 'memberId' => $member->id])
        ->assertGraphQLErrorMessage('Hindi maaaring hiramin ang kopyang ito sa ngayon.');

    expect(Loan::query()->count())->toBe(0);
});

test('the borrowBook mutation rejects ids that do not exist', function () {
    $this->actingAs(User::factory()->librarian()->create())
        ->graphQL(/** @lang GraphQL */ '
            mutation {
                borrowBook(copyId: 999999, memberId: 999999) {
                    id
                }
            }
        ')
        ->assertGraphQLValidationKeys(['copyId', 'memberId']);
});
