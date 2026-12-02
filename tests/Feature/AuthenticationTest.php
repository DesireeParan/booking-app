<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia;

test('login screen renders the Login page', function () {
    $this->get('/login')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/Login')
            ->where('canResetPassword', true)
        );
});

test('register screen renders the Register page', function () {
    $this->get('/register')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/Register'));
});

test('users can authenticate and are redirected to the dashboard', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
});

test('users can register and are redirected to the dashboard', function () {
    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'Password!234',
        'password_confirmation' => 'Password!234',
    ])->assertRedirect('/dashboard');

    $this->assertAuthenticated();
});

test('guests cannot access the dashboard', function () {
    $this->get('/dashboard')->assertRedirect('/login');
});

test('authenticated users can view the dashboard', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Dashboard')
            ->where('auth.user.email', $user->email)
        );
});
