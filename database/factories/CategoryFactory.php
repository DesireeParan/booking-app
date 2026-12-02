<?php

namespace Database\Factories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    /**
     * English and Filipino name pairs used for generated categories.
     *
     * @var list<array{en: string, fil: string}>
     */
    protected const NAME_TRANSLATIONS = [
        ['en' => 'History', 'fil' => 'Kasaysayan'],
        ['en' => 'Science', 'fil' => 'Agham'],
        ['en' => 'Fiction', 'fil' => 'Kathang-isip'],
        ['en' => 'Mathematics', 'fil' => 'Matematika'],
        ['en' => 'Philosophy', 'fil' => 'Pilosopiya'],
    ];

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->randomElement(self::NAME_TRANSLATIONS),
        ];
    }
}
