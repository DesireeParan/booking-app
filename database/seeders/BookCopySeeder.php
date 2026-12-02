<?php

namespace Database\Seeders;

use App\Models\Book;
use App\Models\BookCopy;
use Illuminate\Database\Seeder;

class BookCopySeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * Gives every book one to four physical copies, so the catalogue has
     * titles with a single copy as well as titles with several.
     * Requires BookSeeder to have run first.
     */
    public function run(): void
    {
        Book::query()->each(function (Book $book): void {
            BookCopy::factory()
                ->count(rand(1, 4))
                ->for($book)
                ->create();
        });
    }
}
