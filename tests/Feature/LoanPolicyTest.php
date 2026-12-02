<?php

use App\Models\Loan;
use App\Models\User;

/**
 * Build the person asking, relative to the member who owns the loan.
 */
function loanPolicyActor(string $actor, User $owner): User
{
    return match ($actor) {
        'owner' => $owner,
        'another member' => User::factory()->create(),
        'librarian' => User::factory()->librarian()->create(),
        'admin' => User::factory()->admin()->create(),
    };
}

test('who may view a loan', function (string $actor, bool $allowed) {
    $owner = User::factory()->create();
    $loan = Loan::factory()->for($owner)->create();

    expect(loanPolicyActor($actor, $owner)->can('view', $loan))->toBe($allowed);
})->with([
    'the owner' => ['owner', true],
    'another member' => ['another member', false],
    'a librarian' => ['librarian', true],
    'an admin' => ['admin', true],
]);

test('who may renew a loan', function (string $actor, bool $allowed) {
    $owner = User::factory()->create();
    $loan = Loan::factory()->for($owner)->create();

    expect(loanPolicyActor($actor, $owner)->can('renew', $loan))->toBe($allowed);
})->with([
    'the owner' => ['owner', true],
    'another member' => ['another member', false],
    'a librarian' => ['librarian', false],
    'an admin' => ['admin', false],
]);

test('who may check a copy out and in', function (string $actor, bool $allowed) {
    $user = loanPolicyActor($actor, User::factory()->create());

    expect($user->can('checkOut', Loan::class))->toBe($allowed)
        ->and($user->can('checkIn', Loan::class))->toBe($allowed);
})->with([
    'a member' => ['another member', false],
    'a librarian' => ['librarian', true],
    'an admin' => ['admin', true],
]);
