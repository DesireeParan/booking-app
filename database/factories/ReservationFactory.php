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
     * Indicate that the reserved book is ready for collection.
     */
    public function ready(): static
    {
        $notifiedAt = fake()->dateTimeBetween('-3 days', 'now');

        return $this->state(fn (array $attributes) => [
            'status' => ReservationStatus::Ready,
            'notified_at' => $notifiedAt,
            'expires_at' => (clone $notifiedAt)->modify('+7 days'),
        ]);
    }
}
