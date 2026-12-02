<?php

namespace Database\Factories;

use App\Models\Fine;
use App\Models\Loan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Fine>
 */
class FineFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'loan_id' => Loan::factory(),
            'amount' => fake()->randomFloat(2, 0.5, 50),
            'paid_at' => null,
        ];
    }

    /**
     * Indicate that the fine is still owed.
     */
    public function unpaid(): static
    {
        return $this->state(fn (array $attributes) => [
            'paid_at' => null,
        ]);
    }

    /**
     * Indicate that the fine has been settled.
     */
    public function paid(): static
    {
        return $this->state(fn (array $attributes) => [
            'paid_at' => now()->subDays(5),
        ]);
    }
}
