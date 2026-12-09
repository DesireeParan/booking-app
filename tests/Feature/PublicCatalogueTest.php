<?php

use App\Enums\Role;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Category;
use App\Models\Loan;
use App\Models\User;

/**
 * Build a book that has something to leak: a distinctive barcode, and a
 * member who has it on loan with a due date. Every value a guest must not
 * see is unusual enough to be searched for in the whole response body.
 *
 * @return array{Book, BookCopy, User}
 */
function bookWithALoanOut(): array
{
    $book = Book::factory()->for(Category::factory())->create(['title' => 'Noli Me Tangere']);
    $book->authors()->attach(Author::factory()->create(['name' => 'Jose Rizal']));

    $borrowed = BookCopy::factory()->for($book)->onLoan()->create(['barcode' => 'ZZBARCODE9001']);
    BookCopy::factory()->for($book)->available()->create(['barcode' => 'ZZBARCODE9002']);

    $member = User::factory()->create(['name' => 'Zenaida Borrower']);

    Loan::factory()->for($borrowed, 'bookCopy')->for($member, 'user')->create([
        'due_at' => now()->addDays(7),
        'returned_at' => null,
    ]);

    return [$book, $borrowed, $member];
}

test('a guest gets the catalogue', function () {
    Book::factory()->for(Category::factory())->create();

    $this->get(route('books.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('guest/Catalogue'));
});

test('a guest gets a book page', function () {
    [$book] = bookWithALoanOut();

    $this->get(route('books.show', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('guest/Show')
            ->where('book.data.title', 'Noli Me Tangere'));
});

test('a guest is told availability as counts', function () {
    [$book] = bookWithALoanOut();

    $this->get(route('books.show', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('book.data.copies_count', 2)
            ->where('book.data.available_copies_count', 1)
            ->missing('book.data.copies'));
});

test('no barcode, member name or due date appears anywhere in a guest book page', function () {
    [$book, $copy, $member] = bookWithALoanOut();

    // Searching the whole rendered payload, rather than named keys, so a leak
    // through a key this test never thought of still fails it.
    $body = $this->get(route('books.show', $book))->assertOk()->getContent();

    expect($body)
        ->not->toContain($copy->barcode)
        ->not->toContain('ZZBARCODE9002')
        ->not->toContain($member->name)
        ->not->toContain('user_id')
        ->not->toContain('due_at')
        ->not->toContain('barcode');
});

test('no barcode or member name appears anywhere in the guest catalogue', function () {
    [, $copy, $member] = bookWithALoanOut();

    $body = $this->get(route('books.index'))->assertOk()->getContent();

    expect($body)
        ->not->toContain($copy->barcode)
        ->not->toContain($member->name)
        ->not->toContain('barcode')
        ->not->toContain('due_at');
});

test('a guest book page does not carry the copy list', function () {
    [$book] = bookWithALoanOut();

    $this->get(route('books.show', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->missing('book.data.copies'));
});

test('a signed-in member still sees the copy list and the detail page', function () {
    [$book] = bookWithALoanOut();

    $this->actingAs(User::factory()->create(['role' => Role::Member]))
        ->get(route('books.show', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('books/Show')
            ->where('book.data.title', 'Noli Me Tangere')
            ->has('book.data.copies', 2));
});

test('a signed-in member still sees the member catalogue', function () {
    Book::factory()->count(3)->for(Category::factory())->create();

    $this->actingAs(User::factory()->create(['role' => Role::Member]))
        ->get(route('books.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('books/Index')
            ->has('books.data', 3));
});

test('staff still see the copy list with barcodes', function () {
    [$book, $copy] = bookWithALoanOut();

    $this->actingAs(User::factory()->create(['role' => Role::Librarian]))
        ->get(route('books.show', $book))
        ->assertOk()
        ->assertSee($copy->barcode);
});

test('a guest is still sent to the login page from private pages', function (string $url) {
    $this->get($url)->assertRedirect(route('login'));
})->with([
    'my loans' => fn () => route('my.loans.index'),
    'my reservations' => fn () => route('my.reservations.index'),
    'the check-out desk' => fn () => route('desk.check-out'),
    'the return desk' => fn () => route('desk.return'),
    'the token settings' => fn () => route('settings.tokens.index'),
]);

test('a guest cannot reserve a book', function () {
    $book = Book::factory()->create();

    $this->post(route('books.reserve', $book))->assertRedirect(route('login'));
});
