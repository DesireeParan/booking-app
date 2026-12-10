<?php

use App\Enums\CopyStatus;
use App\Enums\Role;
use App\Http\Requests\StoreLoanRequest;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\User;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

const BORROW_BOOK_MUTATION = /** @lang GraphQL */ '
    mutation ($copyId: ID!, $memberId: ID!) {
        borrowBook(copyId: $copyId, memberId: $memberId) {
            id
            bookCopy {
                barcode
            }
        }
    }
';

test('a guest posting to the check-out desk is sent to the login page', function () {
    $this->post('/desk/loans', ['barcode' => 'x', 'member_id' => 1])
        ->assertRedirect(route('login'));

    expect(Loan::query()->count())->toBe(0);
});

test('a member gets 403 on the check-out desk and nothing is borrowed', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    $this->actingAs($member)
        ->post('/desk/loans', ['barcode' => $copy->barcode, 'member_id' => $member->id])
        ->assertForbidden();

    expect(Loan::query()->count())->toBe(0)
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);
});

test('the check-out form request refuses a member even without the route middleware', function (Role $role, bool $allowed) {
    $request = new StoreLoanRequest;
    $request->setUserResolver(fn () => User::factory()->create(['role' => $role]));

    expect($request->authorize())->toBe($allowed);
})->with([
    'a member' => [Role::Member, false],
    'a librarian' => [Role::Librarian, true],
    'an admin' => [Role::Admin, true],
]);

test('a member gets 403 on the check-out desk page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('desk.check-out'))
        ->assertForbidden();
});

test('staff can open the check-out desk page', function (string $role) {
    $this->actingAs(User::factory()->{$role}()->create())
        ->get(route('desk.check-out'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('desk/CheckOut'));
})->with(['librarian', 'admin']);

test('staff can check a copy out to a member', function (string $role) {
    $staff = User::factory()->{$role}()->create();
    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    $this->actingAs($staff)
        ->from(route('desk.check-out'))
        ->post('/desk/loans', ['barcode' => $copy->barcode, 'member_id' => $member->id])
        ->assertRedirect(route('desk.check-out'))
        ->assertSessionHas('success', 'Loan recorded.')
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('loans', ['user_id' => $member->id, 'book_copy_id' => $copy->id]);

    expect($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
})->with(['librarian', 'admin']);

test('a guest is rejected by the borrowBook mutation', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    $this->graphQL(BORROW_BOOK_MUTATION, ['copyId' => $copy->id, 'memberId' => $member->id])
        ->assertGraphQLErrorMessage('Unauthenticated.');

    expect(Loan::query()->count())->toBe(0);
});

test('a member is rejected by the borrowBook mutation and nothing is borrowed', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    $this->actingAs($member)
        ->graphQL(BORROW_BOOK_MUTATION, ['copyId' => $copy->id, 'memberId' => $member->id])
        ->assertGraphQLErrorMessage('This action is unauthorized.');

    expect(Loan::query()->count())->toBe(0)
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);
});

test('a librarian is accepted by the borrowBook mutation', function () {
    $librarian = User::factory()->librarian()->create();
    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    $this->actingAs($librarian)
        ->graphQL(BORROW_BOOK_MUTATION, ['copyId' => $copy->id, 'memberId' => $member->id])
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.borrowBook.bookCopy.barcode', $copy->barcode);

    $this->assertDatabaseHas('loans', ['user_id' => $member->id, 'book_copy_id' => $copy->id]);

    expect($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
});
