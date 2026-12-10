<?php

namespace Database\Seeders;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Category;
use Illuminate\Database\Seeder;

/**
 * Creates the catalogue itself: 5 categories, 20 authors and 40 books. Each
 * book is filed under one of those categories, credited to one or two of
 * those authors, and given one to four physical copies on the shelf.
 */
class CatalogueSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $categories = Category::factory()->count(5)->create();
        $authors = Author::factory()->count(20)->create();

        Book::factory()
            ->count(40)
            ->recycle($categories)
            ->create()
            ->each(function (Book $book) use ($authors): void {
                $book->authors()->attach(
                    $authors->random(fake()->numberBetween(1, 2))->pluck('id'),
                );

                BookCopy::factory()
                    ->count(fake()->numberBetween(1, 4))
                    ->for($book)
                    ->create();
            });
    }
}
