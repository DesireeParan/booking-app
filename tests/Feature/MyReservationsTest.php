<?php

use App\Models\Book;
use App\Models\Reservation;
use App\Models\User;

test('a guest is sent to the login page', function () {
    $this->get(route('my.reservations.index'))->assertRedirect(route('login'));
});

test('a member sees only their own reservations', function () {
    $member = User::factory()->create();
    $otherMember = User::factory()->create();

    Reservation::factory()
        ->for($member)
        ->for(Book::factory()->create(['title' => 'My Own Hold']))
        ->waiting()
        ->create();

    Reservation::factory()
        ->for($otherMember)
        ->for(Book::factory()->create(['title' => 'Somebody Else Hold']))
        ->waiting()
        ->create();

    $this->actingAs($member)
        ->get(route('my.reservations.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('my/Reservations')
            ->has('reservations.data', 1)
            ->where('reservations.data.0.title', 'My Own Hold'))
        ->assertDontSee('Somebody Else Hold');
});

test('three members waiting for one book are numbered one two and three', function () {
    $book = Book::factory()->create();

    $queue = collect(range(1, 3))->map(fn (): Reservation => Reservation::factory()
        ->for(User::factory()->create())
        ->for($book)
        ->waiting()
        ->create());

    foreach ($queue as $index => $reservation) {
        $this->actingAs($reservation->user)
            ->get(route('my.reservations.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('reservations.data', 1)
                ->where('reservations.data.0.queue_position', $index + 1));
    }
});

test('a ready reservation has a deadline and no place in the queue', function () {
    $member = User::factory()->create();

    Reservation::factory()->for($member)->ready()->create();

    $this->actingAs($member)
        ->get(route('my.reservations.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('reservations.data.0.status', 'ready')
            ->where('reservations.data.0.queue_position', null)
            ->whereNot('reservations.data.0.expires_at', null));
});

test('finished reservations are hidden unless everything is asked for', function () {
    $member = User::factory()->create();

    Reservation::factory()->for($member)->waiting()->create();
    Reservation::factory()->for($member)->create(['status' => 'fulfilled']);
    Reservation::factory()->for($member)->create(['status' => 'cancelled']);

    $this->actingAs($member)
        ->get(route('my.reservations.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('reservations.data', 1));

    $this->actingAs($member)
        ->get(route('my.reservations.index', ['status' => 'all']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('reservations.data', 3));
});
