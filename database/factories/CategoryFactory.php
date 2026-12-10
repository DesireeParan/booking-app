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
     * How many categories this factory has defined so far.
     *
     * Category names are not unique in the database, so once the pairs run out
     * the factory simply goes round again.
     */
    protected static int $generated = 0;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $pair = self::NAME_TRANSLATIONS[self::$generated % count(self::NAME_TRANSLATIONS)];

        self::$generated++;

        return [
            'name' => $pair,
        ];
    }
}
