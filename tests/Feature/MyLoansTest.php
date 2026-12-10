<?php

use App\Models\Author;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Category;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('a guest is sent to the login page', function () {
    $this->get(route('my.loans.index'))->assertRedirect(route('login'));
});

test('a member sees only their own loans', function () {
    $member = User::factory()->create();
    $otherMember = User::factory()->create();

    $mine = BookCopy::factory()->for(Book::factory()->create(['title' => 'My Own Book']))->create();
    $theirs = BookCopy::factory()->for(Book::factory()->create(['title' => 'Somebody Else Book']))->create();

    Loan::factory()->for($member)->for($mine, 'bookCopy')->active()->create();
    Loan::factory()->for($otherMember)->for($theirs, 'bookCopy')->active()->create();

    $response = $this->actingAs($member)
        ->get(route('my.loans.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('my/Loans')
            ->has('loans.data', 1)
            ->where('loans.data.0.title', 'My Own Book'));

    $response->assertDontSee('Somebody Else Book');
});

test('the overdue filter returns only unreturned loans past their due date', function () {
    $member = User::factory()->create();

    $overdue = Loan::factory()->for($member)->overdue()->create();
    Loan::factory()->for($member)->active()->create();
    Loan::factory()->for($member)->returned()->create();

    $this->actingAs($member)
        ->get(route('my.loans.index', ['status' => 'overdue']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('loans.data', 1)
            ->where('loans.data.0.id', $overdue->id)
            ->where('loans.data.0.is_overdue', true));
});

test('the returned filter returns only loans that are back', function () {
    $member = User::factory()->create();

    $returned = Loan::factory()->for($member)->returned()->create();
    Loan::factory()->for($member)->active()->create();
    Loan::factory()->for($member)->overdue()->create();

    $this->actingAs($member)
        ->get(route('my.loans.index', ['status' => 'returned']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('loans.data', 1)
            ->where('loans.data.0.id', $returned->id));
});

test('an overdue loan reports how many days late it is', function () {
    $member = User::factory()->create();

    Loan::factory()->for($member)->create([
        'borrowed_at' => now()->subDays(20),
        'due_at' => now()->subDays(6),
        'returned_at' => null,
    ]);

    $this->actingAs($member)
        ->get(route('my.loans.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('loans.data.0.is_overdue', true)
            ->where('loans.data.0.days_overdue', 6)
            ->where('loans.data.0.can_renew', false));
});

test('a loan returned after its due date is no longer overdue', function () {
    $member = User::factory()->create();

    Loan::factory()->for($member)->create([
        'borrowed_at' => now()->subDays(30),
        'due_at' => now()->subDays(10),
        'returned_at' => now()->subDays(2),
    ]);

    $this->actingAs($member)
        ->get(route('my.loans.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('loans.data.0.is_overdue', false)
            ->where('loans.data.0.days_overdue', 0));
});

test('an unpaid fine is shown with the loan it belongs to', function () {
    $member = User::factory()->create();
    $loan = Loan::factory()->for($member)->overdue()->create();

    Fine::factory()->for($loan)->unpaid()->create(['amount' => 12.50]);

    $this->actingAs($member)
        ->get(route('my.loans.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('loans.data.0.fine.amount', '12.50')
            ->where('loans.data.0.fine.paid', false));
});

test('a status outside the allowed list is rejected', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('my.loans.index', ['status' => 'everything']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('status');
});

test('listing loans does not fire a query per loan', function () {
    $member = User::factory()->create();
    $category = Category::factory()->create();

    foreach (range(1, 10) as $ignored) {
        $book = Book::factory()->for($category)->create();
        $book->authors()->attach(Author::factory()->create());

        $loan = Loan::factory()
            ->for($member)
            ->for(BookCopy::factory()->for($book)->create(), 'bookCopy')
            ->overdue()
            ->create();

        Fine::factory()->for($loan)->unpaid()->create();
    }

    $this->actingAs($member);

    DB::enableQueryLog();

    // Touching every nested relation is what makes the count meaningful: if
    // any of them were loaded lazily, reading them here would fire the extra
    // queries this guard is watching for.
    $this->get(route('my.loans.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('loans.data', 10)
            ->whereNot('loans.data.0.title', null)
            ->has('loans.data.0.authors', 1)
            ->whereNot('loans.data.0.barcode', null)
            ->whereNot('loans.data.0.fine', null));

    expect(count(DB::getQueryLog()))->toBeLessThan(10);

    DB::disableQueryLog();
});
