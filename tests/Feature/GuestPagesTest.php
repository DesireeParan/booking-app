<?php

use App\Enums\Locale;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Category;
use App\Models\User;

test('a guest gets the landing page with its real props', function () {
    $category = Category::factory()->create();
    $book = Book::factory()->for($category)->create(['title' => 'Florante at Laura']);
    $book->authors()->attach(Author::factory()->create(['name' => 'Francisco Balagtas']));
    BookCopy::factory()->count(2)->for($book)->available()->create();

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('guest/Landing')
            ->has('recent.data', 1)
            ->where('recent.data.0.title', 'Florante at Laura')
            ->where('recent.data.0.authors.0', 'Francisco Balagtas')
            ->where('recent.data.0.available_copies_count', 2)
            ->has('categories', 1)
            ->where('categories.0.id', $category->id));
});

test('the landing page shows the most recent books first', function () {
    Book::factory()->create(['title' => 'Older']);
    Book::factory()->create(['title' => 'Newer']);

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('recent.data.0.title', 'Newer'));
});

test('a signed-in member is sent from the landing page to their dashboard', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('home'))
        ->assertRedirect(route('dashboard'));
});

test('a guest gets the catalogue page with its real props', function () {
    $category = Category::factory()->create();
    Book::factory()->count(3)->for($category)->create();

    $this->get(route('books.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('guest/Catalogue')
            ->has('books.data', 3)
            ->where('books.meta.total', 3)
            ->has('categories', 1)
            ->where('filters.search', null));
});

test('the catalogue page keeps the search it was given', function () {
    Book::factory()->create(['title' => 'The Hobbit']);
    Book::factory()->create(['title' => 'Dune']);

    $this->get(route('books.index', ['search' => 'hobb']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('guest/Catalogue')
            ->has('books.data', 1)
            ->where('books.data.0.title', 'The Hobbit')
            ->where('filters.search', 'hobb'));
});

test('a guest gets the book page with its real props', function () {
    $book = Book::factory()->for(Category::factory())->create([
        'title' => 'Noli Me Tangere',
        'isbn' => '9789712345678',
        'published_year' => 1887,
    ]);
    $book->authors()->attach(Author::factory()->create(['name' => 'Jose Rizal']));
    BookCopy::factory()->for($book)->available()->create();
    BookCopy::factory()->for($book)->onLoan()->create();

    $this->get(route('books.show', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('guest/Show')
            ->where('book.data.title', 'Noli Me Tangere')
            ->where('book.data.isbn', '9789712345678')
            ->where('book.data.published_year', 1887)
            ->where('book.data.authors.0', 'Jose Rizal')
            ->where('book.data.copies_count', 2)
            ->where('book.data.available_copies_count', 1));
});

test('every guest page is given the translation lines it renders', function (string $url) {
    Book::factory()->for(Category::factory())->create();

    $this->get($url)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('locale', 'en')
            ->where('translations.Catalogue', 'Catalogue')
            ->where('translations.Log in', 'Log in'));
})->with([
    'the landing page' => fn () => route('home'),
    'the catalogue' => fn () => route('books.index'),
    'a book page' => fn () => route('books.show', Book::factory()->create()),
]);

test('a guest who picks Filipino is given the Filipino lines', function () {
    $this->post(route('locale.update'), ['locale' => Locale::Fil->value])
        ->assertRedirect();

    $this->get(route('books.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('locale', 'fil')
            ->where('translations.Catalogue', 'Katalogo'));
});

test('a language nobody supports is refused', function () {
    $this->post(route('locale.update'), ['locale' => 'xx'])
        ->assertSessionHasErrors('locale');

    $this->get(route('books.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('locale', 'en'));
});

test('the landing page counts the collection for the header and the strip', function () {
    $fiction = Category::factory()->create();
    $history = Category::factory()->create();

    $first = Book::factory()->for($fiction)->create();
    $second = Book::factory()->for($fiction)->create();
    Book::factory()->for($history)->create();

    // Four copies owned, of which one is out on loan.
    BookCopy::factory()->count(2)->for($first)->available()->create();
    BookCopy::factory()->for($second)->available()->create();
    BookCopy::factory()->for($second)->onLoan()->create();

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('stats.titles', 3)
            ->where('stats.categories', 2)
            ->where('stats.copies', 4)
            ->where('stats.available', 3)
            ->etc());
});

test('each category carries how many titles sit in it', function (string $route) {
    $fiction = Category::factory()->create();
    $history = Category::factory()->create();

    Book::factory()->count(2)->for($fiction)->create();
    Book::factory()->for($history)->create();

    $this->get(route($route))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('categories', 2)
            ->where('categories.0.books_count', 2)
            ->where('categories.1.books_count', 1)
            ->etc());
})->with([
    'the landing page' => 'home',
    'the catalogue' => 'books.index',
]);

test('the catalogue can sort the emptiest shelves first', function () {
    $plenty = Book::factory()->create(['title' => 'Plenty On The Shelf']);
    $scarce = Book::factory()->create(['title' => 'Nothing Left']);

    BookCopy::factory()->count(3)->for($plenty)->available()->create();
    BookCopy::factory()->for($scarce)->onLoan()->create();

    $this->get(route('books.index', ['sort' => 'available']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('books.data.0.title', 'Nothing Left')
            ->where('books.data.1.title', 'Plenty On The Shelf')
            ->etc());
});

test('the catalogue refuses a sort it does not offer', function () {
    $this->get(route('books.index', ['sort' => 'member_name']))
        ->assertSessionHasErrors('sort');
});
