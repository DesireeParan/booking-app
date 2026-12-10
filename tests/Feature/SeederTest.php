<?php

use App\Enums\CopyStatus;
use App\Enums\Locale;
use App\Enums\ReservationStatus;
use App\Enums\Role;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

test('the known accounts exist with the right role and language', function () {
    $admin = User::where('email', 'admin@library.test')->first();
    $librarian = User::where('email', 'librarian@library.test')->first();
    $member = User::where('email', 'member@library.test')->first();
    $miguel = User::where('email', 'miguel@library.test')->first();

    expect($admin)->not->toBeNull()
        ->and($admin->name)->toBe('Admin')
        ->and($admin->role)->toBe(Role::Admin);

    expect($librarian)->not->toBeNull()
        ->and($librarian->name)->toBe('Librarian')
        ->and($librarian->role)->toBe(Role::Librarian);

    expect($member)->not->toBeNull()
        ->and($member->role)->toBe(Role::Member)
        ->and($member->locale)->toBe(Locale::En);

    expect($miguel)->not->toBeNull()
        ->and($miguel->role)->toBe(Role::Member)
        ->and($miguel->locale)->toBe(Locale::Fil);
});

test('the catalogue holds 40 books, each with an author and a copy', function () {
    expect(Book::count())->toBe(40)
        ->and(Book::doesntHave('authors')->count())->toBe(0)
        ->and(Book::doesntHave('copies')->count())->toBe(0);
});

test('every copy that is still out is marked as on loan', function () {
    $copiesStillOut = Loan::query()
        ->whereNull('returned_at')
        ->pluck('book_copy_id');

    expect($copiesStillOut)->not->toBeEmpty();

    $wronglyMarked = BookCopy::query()
        ->whereIn('id', $copiesStillOut)
        ->where('status', '!=', CopyStatus::OnLoan)
        ->count();

    expect($wronglyMarked)->toBe(0);
});

test('no copy is marked on loan without an open loan to justify it', function () {
    $contradictory = BookCopy::query()
        ->where('status', CopyStatus::OnLoan)
        ->whereDoesntHave('loans', fn ($query) => $query->whereNull('returned_at'))
        ->count();

    expect($contradictory)->toBe(0);
});

test('a returned loan leaves its copy back on the shelf', function () {
    $returnedCopyIds = Loan::query()
        ->whereNotNull('returned_at')
        ->whereDoesntHave('bookCopy.loans', fn ($query) => $query->whereNull('returned_at'))
        ->pluck('book_copy_id');

    expect($returnedCopyIds)->not->toBeEmpty();

    $stillMarkedOut = BookCopy::query()
        ->whereIn('id', $returnedCopyIds)
        ->where('status', CopyStatus::OnLoan)
        ->count();

    expect($stillMarkedOut)->toBe(0);
});

test('an overdue loan carries an unpaid fine', function () {
    $overdue = Loan::query()
        ->whereNull('returned_at')
        ->where('due_at', '<', now())
        ->whereHas('fine', fn ($query) => $query->whereNull('paid_at'))
        ->get();

    expect($overdue)->not->toBeEmpty()
        ->and($overdue->first()->fine->amount)->toBeGreaterThan(0);
});

test('a reservation is ready for collection', function () {
    $ready = Reservation::where('status', ReservationStatus::Ready)->get();

    expect($ready)->not->toBeEmpty()
        ->and($ready->first()->notified_at)->not->toBeNull()
        ->and($ready->first()->expires_at)->not->toBeNull();
});
