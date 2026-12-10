<?php

use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Enums\Role;
use App\Http\Requests\ReturnLoanRequest;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Routing\Route;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

const RETURN_BOOK_MUTATION = /** @lang GraphQL */ '
    mutation ($loanId: ID!) {
        returnBook(loanId: $loanId) {
            id
            returned_at
            fine {
                amount
            }
            bookCopy {
                status
            }
        }
    }
';

/**
 * A late loan for a copy that is out, with a member waiting for the book.
 *
 * @return array{0: Loan, 1: Reservation}
 */
function lateLoanWithSomeoneWaiting(): array
{
    $copy = BookCopy::factory()->onLoan()->create();
    $loan = Loan::factory()->for($copy, 'bookCopy')->create([
        'borrowed_at' => now()->subDays(30),
        'due_at' => now()->subDays(5)->subMinute(),
    ]);
    $reservation = Reservation::factory()->waiting()->create(['book_id' => $copy->book_id]);

    return [$loan, $reservation];
}

test('a guest posting to the return desk is sent to the login page', function () {
    [$loan] = lateLoanWithSomeoneWaiting();

    $this->post("/desk/loans/{$loan->id}/return")->assertRedirect(route('login'));

    expect($loan->fresh()->returned_at)->toBeNull();
});

test('a member gets 403 on the return desk and nothing is returned', function () {
    [$loan, $reservation] = lateLoanWithSomeoneWaiting();

    $this->actingAs(User::factory()->create())
        ->post("/desk/loans/{$loan->id}/return")
        ->assertForbidden();

    expect($loan->fresh()->returned_at)->toBeNull()
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Waiting)
        ->and(Fine::query()->count())->toBe(0);
});

test('the return form request refuses a member even without the route middleware', function (Role $role, bool $allowed) {
    $loan = Loan::factory()->create();
    $request = new ReturnLoanRequest;
    $request->setUserResolver(fn () => User::factory()->create(['role' => $role]));
    $request->setRouteResolver(function () use ($request, $loan) {
        $route = new Route('POST', '/desk/loans/{loan}/return', []);
        $route->bind($request);
        $route->setParameter('loan', $loan);

        return $route;
    });

    expect($request->authorize())->toBe($allowed);
})->with([
    'a member' => [Role::Member, false],
    'a librarian' => [Role::Librarian, true],
    'an admin' => [Role::Admin, true],
]);

test('a member gets 403 on the return desk page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('desk.return'))
        ->assertForbidden();
});

test('staff can open the return desk page', function (string $role) {
    $this->actingAs(User::factory()->{$role}()->create())
        ->get(route('desk.return'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('desk/Return'));
})->with(['librarian', 'admin']);

test('staff can return a loan at the desk', function (string $role) {
    [$loan, $reservation] = lateLoanWithSomeoneWaiting();

    $this->actingAs(User::factory()->{$role}()->create())
        ->from(route('desk.return'))
        ->post("/desk/loans/{$loan->id}/return")
        ->assertRedirect(route('desk.return'))
        ->assertSessionHas('success', 'Return recorded.')
        ->assertSessionHasNoErrors();

    expect($loan->fresh()->returned_at)->not->toBeNull()
        ->and(Fine::query()->sole()->amount)->toBe('50.00')
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::OnHold);
})->with(['librarian', 'admin']);

test('returning the same loan twice at the desk shows the reason on the loan id field', function () {
    [$loan] = lateLoanWithSomeoneWaiting();
    $librarian = User::factory()->librarian()->create();

    $this->actingAs($librarian)->post("/desk/loans/{$loan->id}/return")->assertSessionHasNoErrors();

    $this->actingAs($librarian)
        ->post("/desk/loans/{$loan->id}/return")
        ->assertSessionHasErrors(['loan_id' => 'This loan has already been returned.']);

    expect(Fine::query()->count())->toBe(1);
});

test('a lost copy is refused at the desk with the reason on the loan id field', function () {
    $copy = BookCopy::factory()->lost()->create();
    $loan = Loan::factory()->for($copy, 'bookCopy')->active()->create();

    $this->actingAs(User::factory()->librarian()->create())
        ->post("/desk/loans/{$loan->id}/return")
        ->assertSessionHasErrors('loan_id');

    expect($loan->fresh()->returned_at)->toBeNull()
        ->and($copy->fresh()->status)->toBe(CopyStatus::Lost);
});

test('the return desk refuses a loan id that is not a number', function (string $id) {
    $this->actingAs(User::factory()->librarian()->create())
        ->post("/desk/loans/{$id}/return")
        ->assertNotFound();
})->with(['letters' => 'abc', 'too large for a bigint' => '99999999999999999999']);

test('returning a loan that does not exist is a 404', function () {
    $this->actingAs(User::factory()->librarian()->create())
        ->post('/desk/loans/999999/return')
        ->assertNotFound();
});

test('a guest is rejected by the returnBook mutation', function () {
    [$loan] = lateLoanWithSomeoneWaiting();

    $this->graphQL(RETURN_BOOK_MUTATION, ['loanId' => $loan->id])
        ->assertGraphQLErrorMessage('Unauthenticated.');

    expect($loan->fresh()->returned_at)->toBeNull();
});

test('a member is rejected by the returnBook mutation and nothing is returned', function () {
    [$loan, $reservation] = lateLoanWithSomeoneWaiting();

    $this->actingAs(User::factory()->create())
        ->graphQL(RETURN_BOOK_MUTATION, ['loanId' => $loan->id])
        ->assertGraphQLErrorMessage('This action is unauthorized.');

    expect($loan->fresh()->returned_at)->toBeNull()
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Waiting)
        ->and(Fine::query()->count())->toBe(0);
});

test('a librarian is accepted by the returnBook mutation, which does the same work as the desk', function () {
    [$loan, $reservation] = lateLoanWithSomeoneWaiting();

    $this->actingAs(User::factory()->librarian()->create())
        ->graphQL(RETURN_BOOK_MUTATION, ['loanId' => $loan->id])
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.returnBook.id', (string) $loan->id)
        ->assertJsonPath('data.returnBook.fine.amount', '50.00')
        ->assertJsonPath('data.returnBook.bookCopy.status', 'OnHold');

    expect($loan->fresh()->returned_at)->not->toBeNull()
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($reservation->fresh()->copy_id)->toBe($loan->book_copy_id);
});

test('the returnBook mutation reports a second return as an error carrying the reason', function () {
    [$loan] = lateLoanWithSomeoneWaiting();
    $librarian = User::factory()->librarian()->create();

    $this->actingAs($librarian)->graphQL(RETURN_BOOK_MUTATION, ['loanId' => $loan->id])->assertGraphQLErrorFree();

    $this->actingAs($librarian)
        ->graphQL(RETURN_BOOK_MUTATION, ['loanId' => $loan->id])
        ->assertGraphQLErrorMessage('This loan has already been returned.');

    expect(Fine::query()->count())->toBe(1);
});

test('returnBook refuses a loan id that is not a number with a validation error', function (string $id) {
    $this->actingAs(User::factory()->librarian()->create())
        ->graphQL(RETURN_BOOK_MUTATION, ['loanId' => $id])
        ->assertGraphQLValidationKeys(['loanId']);
})->with(['letters' => 'abc', 'too large for a bigint' => '99999999999999999999']);
