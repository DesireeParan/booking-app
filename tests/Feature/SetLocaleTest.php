<?php

use App\Enums\Locale;
use App\Models\User;

test('a logged in user gets the language saved on their account', function () {
    $user = User::factory()->filipino()->create();

    $this->actingAs($user)->get(route('dashboard'))->assertOk();

    expect(app()->getLocale())->toBe('fil');
});

test('a guest falls back to the default language', function () {
    $this->get(route('home'))->assertOk();

    expect(app()->getLocale())->toBe('en');
});

test('a guest keeps the language they chose earlier in the session', function () {
    $this->withSession(['locale' => 'fil'])->get(route('home'))->assertOk();

    expect(app()->getLocale())->toBe('fil');
});

test('an unsupported language is ignored', function () {
    $this->withSession(['locale' => 'xx'])->get(route('home'))->assertOk();

    expect(app()->getLocale())->toBe('en');
});

test('a user reports their saved language as their notification preference', function () {
    $user = User::factory()->filipino()->create();

    expect($user->locale)->toBe(Locale::Fil)
        ->and($user->preferredLocale())->toBe('fil');
});
