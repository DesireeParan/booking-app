<?php

namespace Database\Factories;

use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Loan>
 */
class LoanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $borrowedAt = fake()->dateTimeBetween('-60 days', '-1 day');

        return [
            'user_id' => User::factory(),
            'book_copy_id' => BookCopy::factory(),
            'borrowed_at' => $borrowedAt,
            'due_at' => (clone $borrowedAt)->modify('+14 days'),
            'returned_at' => null,
            'renewals' => fake()->numberBetween(0, 2),
        ];
    }

    /**
     * Indicate that the loan has been returned.
     */
    public function returned(): static
    {
        return $this->state(fn (array $attributes) => [
            'returned_at' => fake()->dateTimeBetween($attributes['borrowed_at'], 'now'),
        ]);
    }

    /**
     * Indicate that the loan is past its due date and still out.
     */
    public function overdue(): static
    {
        return $this->state(function (array $attributes) {
            $borrowedAt = fake()->dateTimeBetween('-90 days', '-30 days');

            return [
                'borrowed_at' => $borrowedAt,
                'due_at' => (clone $borrowedAt)->modify('+14 days'),
                'returned_at' => null,
            ];
        });
    }
}
