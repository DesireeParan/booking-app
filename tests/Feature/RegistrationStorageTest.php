<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

test('registration stores name and email in plain text but hashes the password', function () {
    $this->post('/register', [
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'password' => 'Password!234',
        'password_confirmation' => 'Password!234',
    ])->assertRedirect('/dashboard');

    // Read the RAW row, bypassing Eloquent casts/accessors.
    $row = DB::table('users')->where('email', 'ada@example.com')->first();

    // Name and email are stored as readable plain text.
    expect($row->name)->toBe('Ada Lovelace')
        ->and($row->email)->toBe('ada@example.com');

    // Password is NOT stored in plain text.
    expect($row->password)->not->toBe('Password!234');

    // It is a bcrypt hash ($2y$ prefix, 60 chars) that verifies correctly.
    expect($row->password)->toStartWith('$2y$')
        ->and(strlen($row->password))->toBe(60)
        ->and(Hash::check('Password!234', $row->password))->toBeTrue()
        ->and(Hash::check('wrong-password', $row->password))->toBeFalse();
});

test('the password is hidden from array and JSON serialization', function () {
    $user = User::factory()->create();

    expect($user->toArray())->not->toHaveKey('password')
        ->and($user->toArray())->not->toHaveKey('remember_token');
});
