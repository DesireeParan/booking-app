<?php

use App\Actions\RenewLoan;
use App\Models\Loan;
use App\Models\User;
use App\Policies\LoanPolicy;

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

test('who may renew a loan on a member’s behalf at the desk', function (string $actor, bool $allowed) {
    $owner = User::factory()->create();
    $loan = Loan::factory()->for($owner)->create();

    expect(loanPolicyActor($actor, $owner)->can('renewForMember', $loan))->toBe($allowed);
})->with([
    // The owner renews through `renew`, not through the desk ability.
    'the owner' => ['owner', false],
    'another member' => ['another member', false],
    'a librarian' => ['librarian', true],
    'an admin' => ['admin', true],
]);

test('no role is given a way around the renewal rules', function () {
    // Staff may ask on a member's behalf, but the policy has no ability that
    // lifts a rule, and RenewLoan takes no flag to skip one.
    $abilities = collect(get_class_methods(LoanPolicy::class))
        ->filter(fn (string $method): bool => str_contains(strtolower($method), 'renew'))
        ->values()
        ->all();

    expect($abilities)->toBe(['renew', 'renewForMember']);

    $parameters = collect((new ReflectionMethod(RenewLoan::class, 'handle'))->getParameters())
        ->map(fn (ReflectionParameter $parameter): string => $parameter->getName())
        ->all();

    expect($parameters)->toBe(['loan', 'actor']);
});
