<?php

use App\Models\Reservation;
use App\Models\User;

/**
 * Build the person asking, relative to the member who owns the reservation.
 */
function reservationPolicyActor(string $actor, User $owner): User
{
    return match ($actor) {
        'owner' => $owner,
        'another member' => User::factory()->create(),
        'librarian' => User::factory()->librarian()->create(),
        'admin' => User::factory()->admin()->create(),
    };
}

test('who may view and cancel a reservation', function (string $actor, bool $allowed) {
    $owner = User::factory()->create();
    $reservation = Reservation::factory()->for($owner)->create();
    $user = reservationPolicyActor($actor, $owner);

    expect($user->can('view', $reservation))->toBe($allowed)
        ->and($user->can('cancel', $reservation))->toBe($allowed);
})->with([
    'the owner' => ['owner', true],
    'another member' => ['another member', false],
    'a librarian' => ['librarian', true],
    'an admin' => ['admin', true],
]);
