<?php

use App\Models\Author;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('a guest may browse the catalogue', function () {
    // The catalogue is public. What a guest is shown, and what they are not,
    // is asserted in full in PublicCatalogueTest.
    Book::factory()->for(Category::factory())->create();

    $this->get(route('books.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('guest/Catalogue'));
});

test('a member sees twelve books on the first page', function () {
    Book::factory()->count(15)->for(Category::factory())->create();

    $this->actingAs(User::factory()->create())
        ->get(route('books.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('books/Index')
            ->has('books.data', 12)
            ->where('books.meta.total', 15));
});

test('search returns only books whose title matches', function () {
    Book::factory()->create(['title' => 'The Hobbit']);
    Book::factory()->create(['title' => 'Dune']);

    $this->actingAs(User::factory()->create())
        ->get(route('books.index', ['search' => 'hobb']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('books.data', 1)
            ->where('books.data.0.title', 'The Hobbit'));
});

test('search ignores case, so hobbit finds The HOBBIT', function () {
    // PostgreSQL's LIKE is case-sensitive. This only passes because the
    // catalogue uses ILIKE there, so it fails if that is turned into LIKE.
    Book::factory()->create(['title' => 'The HOBBIT']);
    Book::factory()->create(['title' => 'Dune']);

    $this->actingAs(User::factory()->create())
        ->get(route('books.index', ['search' => 'hobbit']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('books.data', 1)
            ->where('books.data.0.title', 'The HOBBIT'));
});

test('search also matches the description in the reader own language', function (string $locale, string $word, string $expectedTitle) {
    // Each word below exists in one language's text and nowhere in the other's,
    // so a search can only find the book through the reader's own language.
    // Hard-coding either language makes one of the rows fail.
    Book::factory()->create([
        'title' => 'Unrelated Title',
        'description' => ['en' => 'A tale of dragons', 'fil' => 'Kuwento tungkol sa kalabaw'],
    ]);
    Book::factory()->create([
        'title' => 'Another Book',
        'description' => ['en' => 'A tale of robots', 'fil' => 'Kuwento tungkol sa makina'],
    ]);

    $reader = User::factory()->create(['locale' => $locale]);

    $this->actingAs($reader)
        ->get(route('books.index', ['search' => $word]))
        ->assertOk()
        ->assertInertia(fn ($page) => $expectedTitle === ''
            ? $page->has('books.data', 0)
            : $page->has('books.data', 1)->where('books.data.0.title', $expectedTitle));
})->with([
    'a Filipino reader finds a Filipino word' => ['fil', 'kalabaw', 'Unrelated Title'],
    'an English reader does not find a Filipino word' => ['en', 'kalabaw', ''],
    'an English reader finds an English word' => ['en', 'dragons', 'Unrelated Title'],
    'a Filipino reader does not find an English word' => ['fil', 'dragons', ''],
]);

test('filtering by category returns only that category books', function () {
    $history = Category::factory()->create();
    $science = Category::factory()->create();

    Book::factory()->count(2)->for($history)->create();
    Book::factory()->count(3)->for($science)->create();

    $this->actingAs(User::factory()->create())
        ->get(route('books.index', ['category' => $history->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('books.data', 2));
});

test('the available filter hides a book whose copies are all on loan', function () {
    $onShelf = Book::factory()->create(['title' => 'On The Shelf']);
    BookCopy::factory()->for($onShelf)->available()->create();

    $allOut = Book::factory()->create(['title' => 'All Checked Out']);
    BookCopy::factory()->count(2)->for($allOut)->onLoan()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('books.index', ['available' => 1]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('books.data', 1)
            ->where('books.data.0.title', 'On The Shelf'));
});

test('a category that does not exist is rejected', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('books.index', ['category' => 999999]))
        ->assertSessionHasErrors('category');
});

test('a sort value outside the allowed list is rejected', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('books.index', ['sort' => 'id; drop table books']))
        ->assertSessionHasErrors('sort');
});

test('the detail page shows the book with its authors and copies', function () {
    $book = Book::factory()->create(['title' => 'Noli Me Tangere']);
    $book->authors()->attach(Author::factory()->create(['name' => 'Jose Rizal']));
    BookCopy::factory()->count(2)->for($book)->available()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('books.show', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('books/Show')
            ->where('book.data.title', 'Noli Me Tangere')
            ->where('book.data.authors.0', 'Jose Rizal')
            ->has('book.data.copies', 2)
            ->where('book.data.available_copies_count', 2));
});

test('listing books does not fire a query per book', function () {
    $books = Book::factory()->count(12)->for(Category::factory())->create();

    foreach ($books as $book) {
        $book->authors()->attach(Author::factory()->create());
        BookCopy::factory()->count(2)->for($book)->available()->create();
    }

    $this->actingAs(User::factory()->create());

    DB::enableQueryLog();

    $this->get(route('books.index'))->assertOk();

    expect(count(DB::getQueryLog()))->toBeLessThan(10);

    DB::disableQueryLog();
});
