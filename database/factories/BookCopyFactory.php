<?php

namespace Database\Factories;

use App\Enums\CopyStatus;
use App\Models\Book;
use App\Models\BookCopy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookCopy>
 */
class BookCopyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'book_id' => Book::factory(),
            'barcode' => fake()->unique()->ean13(),
            'status' => CopyStatus::Available,
        ];
    }

    /**
     * Indicate that the copy is on the shelf and can be borrowed.
     */
    public function available(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CopyStatus::Available,
        ]);
    }

    /**
     * Indicate that the copy is currently out with a member.
     */
    public function onLoan(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CopyStatus::OnLoan,
        ]);
    }

    /**
     * Indicate that the copy is held at the desk for a reservation.
     */
    public function onHold(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CopyStatus::OnHold,
        ]);
    }

    /**
     * Indicate that the copy can no longer be found.
     */
    public function lost(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CopyStatus::Lost,
        ]);
    }
}
