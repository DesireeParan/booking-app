<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware(['web', 'auth', 'role:admin'])->get('/probe/admin-only', fn () => 'admitted');
    Route::middleware(['web', 'auth', 'role:librarian,admin'])->get('/probe/staff', fn () => 'admitted');
    Route::middleware(['web', 'auth', 'role:cleaner'])->get('/probe/misspelt', fn () => 'admitted');
    Route::middleware(['web', 'role:admin'])->get('/probe/no-auth', fn () => 'admitted');
});

test('a user holding the role gets through', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get('/probe/admin-only')
        ->assertOk()
        ->assertSee('admitted');
});

test('a signed-in user without the role gets 403, not a redirect', function (Role $role) {
    $this->actingAs(User::factory()->create(['role' => $role]))
        ->get('/probe/admin-only')
        ->assertForbidden();
})->with([Role::Member, Role::Librarian]);

test('any one of several listed roles is enough', function (Role $role) {
    $this->actingAs(User::factory()->create(['role' => $role]))
        ->get('/probe/staff')
        ->assertOk();
})->with([Role::Librarian, Role::Admin]);

test('a member is refused by a role list that leaves members out', function () {
    $this->actingAs(User::factory()->create(['role' => Role::Member]))
        ->get('/probe/staff')
        ->assertForbidden();
});

test('a role name that is not a Role case fails loudly instead of locking everyone out quietly', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get('/probe/misspelt')
        ->assertStatus(500);
});

test('a guest on a route with only the role middleware is treated as unauthenticated', function () {
    $this->get('/probe/no-auth')->assertRedirect(route('login'));
});
