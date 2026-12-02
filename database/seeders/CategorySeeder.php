<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    /**
     * The categories every library starts with.
     *
     * @var array<int, array<string, string>>
     */
    private const CATEGORIES = [
        ['en' => 'Fiction', 'fil' => 'Kathang-isip'],
        ['en' => 'Non-fiction', 'fil' => 'Di-kathang-isip'],
        ['en' => 'Philippine Literature', 'fil' => 'Panitikang Filipino'],
        ['en' => 'History', 'fil' => 'Kasaysayan'],
        ['en' => 'Science', 'fil' => 'Agham'],
        ['en' => 'Mathematics', 'fil' => 'Matematika'],
        ['en' => 'Technology', 'fil' => 'Teknolohiya'],
        ['en' => 'Biography', 'fil' => 'Talambuhay'],
        ['en' => 'Poetry', 'fil' => 'Tula'],
        ['en' => 'Reference', 'fil' => 'Sanggunian'],
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach (self::CATEGORIES as $name) {
            Category::query()
                ->whereJsonContains('name->en', $name['en'])
                ->firstOr(fn () => Category::create(['name' => $name]));
        }
    }
}
