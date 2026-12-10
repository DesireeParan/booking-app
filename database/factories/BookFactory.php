<?php

namespace Database\Factories;

use App\Models\Book;
use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Book>
 */
class BookFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(3),
            'isbn' => fake()->unique()->isbn13(),
            'description' => [
                'en' => fake()->paragraph(),
                'fil' => fake()->paragraph(),
            ],
            'published_year' => fake()->numberBetween(1950, (int) date('Y')),
            'cover_path' => null,
            'category_id' => Category::factory(),
        ];
    }

    /**
     * Indicate that the book has a cover image.
     */
    public function withCover(): static
    {
        return $this->state(fn (array $attributes) => [
            'cover_path' => 'covers/'.fake()->uuid().'.jpg',
        ]);
    }
}
