<?php

namespace Database\Seeders;

use App\Models\Author;
use App\Models\Book;
use App\Models\Category;
use Illuminate\Database\Seeder;

class BookSeeder extends Seeder
{
    /**
     * Titles that should always be present, mapped to the English name of
     * their category and the names of their authors.
     *
     * @var array<int, array{title: string, category: string, year: int, authors: array<int, string>}>
     */
    private const BOOKS = [
        ['title' => 'Noli Me Tángere', 'category' => 'Philippine Literature', 'year' => 1887, 'authors' => ['José Rizal']],
        ['title' => 'El Filibusterismo', 'category' => 'Philippine Literature', 'year' => 1891, 'authors' => ['José Rizal']],
        ['title' => 'The Woman Who Had Two Navels', 'category' => 'Fiction', 'year' => 1961, 'authors' => ['Nick Joaquín']],
        ['title' => 'Dekada \'70', 'category' => 'Philippine Literature', 'year' => 1983, 'authors' => ['Lualhati Bautista']],
        ['title' => 'Dogeaters', 'category' => 'Fiction', 'year' => 1990, 'authors' => ['Jessica Hagedorn']],
        ['title' => 'Insurrecto', 'category' => 'Fiction', 'year' => 2018, 'authors' => ['Gina Apostol']],
        ['title' => 'America Is in the Heart', 'category' => 'Biography', 'year' => 1946, 'authors' => ['Carlos Bulosan']],
        ['title' => 'Looking Back', 'category' => 'History', 'year' => 1990, 'authors' => ['Ambeth Ocampo']],
    ];

    /**
     * Run the database seeds.
     *
     * Requires CategorySeeder and AuthorSeeder to have run first.
     */
    public function run(): void
    {
        foreach (self::BOOKS as $entry) {
            $category = Category::query()
                ->whereJsonContains('name->en', $entry['category'])
                ->firstOrFail();

            $book = Book::firstOrCreate(
                ['title' => $entry['title']],
                [
                    'category_id' => $category->id,
                    'published_year' => $entry['year'],
                    'isbn' => fake()->unique()->isbn13(),
                    'description' => [
                        'en' => fake()->paragraph(),
                        'fil' => fake()->paragraph(),
                    ],
                ],
            );

            $authorIds = Author::query()
                ->whereIn('name', $entry['authors'])
                ->pluck('id');

            $book->authors()->syncWithoutDetaching($authorIds);
        }

        Book::factory()
            ->count(40)
            ->recycle(Category::all())
            ->create()
            ->each(function (Book $book): void {
                $book->authors()->syncWithoutDetaching(
                    Author::query()->inRandomOrder()->limit(rand(1, 2))->pluck('id'),
                );
            });
    }
}
