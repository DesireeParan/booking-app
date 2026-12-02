<?php

namespace Database\Factories;

use App\Enums\ReservationStatus;
use App\Models\Book;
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
     */
    public function ready(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ReservationStatus::Ready,
            'notified_at' => now(),
            'expires_at' => now()->addDays(3),
        ]);
    }
}
