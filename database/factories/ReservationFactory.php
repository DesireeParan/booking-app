<?php

namespace Database\Factories;

use App\Enums\ReservationStatus;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Reservation>
 */
class ReservationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'book_id' => Book::factory(),
            'copy_id' => null,
            'status' => ReservationStatus::Waiting,
            'notified_at' => null,
            'expires_at' => null,
        ];
    }

    /**
     * Indicate that the member is still queueing for a copy.
     */
    public function waiting(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ReservationStatus::Waiting,
            'notified_at' => null,
            'expires_at' => null,
        ]);
    }

    /**
     * Indicate that a copy is waiting at the desk for collection.
     *
     * Unless a copy is named with holding(), a new on-hold copy of the
     * reservation's book is created to be the one kept for it.
     */
    public function ready(): static
    {
        return $this->state(fn (array $attributes) => [
            'copy_id' => fn (array $resolved) => BookCopy::factory()->onHold()->state(['book_id' => $resolved['book_id']]),
            'status' => ReservationStatus::Ready,
            'notified_at' => now(),
            'expires_at' => now()->addDays(3),
        ]);
    }

    /**
     * Indicate that this reservation is ready and the given copy is the one kept for it.
     */
    public function holding(BookCopy $copy): static
    {
        return $this->ready()->state(fn (array $attributes) => [
            'book_id' => $copy->book_id,
            'copy_id' => $copy->getKey(),
        ]);
    }
}
