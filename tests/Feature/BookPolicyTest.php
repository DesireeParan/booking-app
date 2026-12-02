<?php

use App\Enums\Role;
use App\Models\Book;
use App\Models\User;

test('anyone signed in may browse and open books', function (Role $role) {
    $user = User::factory()->create(['role' => $role]);
    $book = Book::factory()->create();

    expect($user->can('viewAny', Book::class))->toBeTrue()
        ->and($user->can('view', $book))->toBeTrue();
})->with([Role::Member, Role::Librarian, Role::Admin]);

test('only staff may create, update and delete books', function (Role $role, bool $allowed) {
    $user = User::factory()->create(['role' => $role]);
    $book = Book::factory()->create();

    expect($user->can('create', Book::class))->toBe($allowed)
        ->and($user->can('update', $book))->toBe($allowed)
        ->and($user->can('delete', $book))->toBe($allowed);
})->with([
    'a member' => [Role::Member, false],
    'a librarian' => [Role::Librarian, true],
    'an admin' => [Role::Admin, true],
]);
