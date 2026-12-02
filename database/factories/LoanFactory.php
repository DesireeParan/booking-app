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
        return [
            'user_id' => User::factory(),
            'book_copy_id' => BookCopy::factory(),
            'borrowed_at' => now()->subDays(3),
            'due_at' => now()->addDays(11),
            'returned_at' => null,
            'renewals' => 0,
        ];
    }

    /**
     * Indicate that the loan is out and not yet due.
     */
    public function active(): static
    {
        return $this->state(fn (array $attributes) => [
            'borrowed_at' => now()->subDays(3),
            'due_at' => now()->addDays(11),
            'returned_at' => null,
        ]);
    }

    /**
     * Indicate that the loan is past its due date and still out.
     */
    public function overdue(): static
    {
        return $this->state(fn (array $attributes) => [
            'borrowed_at' => now()->subDays(20),
            'due_at' => now()->subDays(6),
            'returned_at' => null,
        ]);
    }

    /**
     * Indicate that the loan has been returned.
     */
    public function returned(): static
    {
        return $this->state(fn (array $attributes) => [
            'borrowed_at' => now()->subDays(30),
            'due_at' => now()->subDays(16),
            'returned_at' => now()->subDays(18),
        ]);
    }
}
