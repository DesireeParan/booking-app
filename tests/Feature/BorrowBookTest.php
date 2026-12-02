<?php

use App\Actions\BorrowBook;
use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\BorrowLimitReached;
use App\Exceptions\CopyNotAvailable;
use App\Exceptions\CopyOnHoldForAnother;
use App\Exceptions\MemberHasOverdueLoan;
use App\Exceptions\MemberHasUnpaidFine;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;

test('a member borrows an available copy, due in 14 days, and the copy goes on loan', function () {
    $this->freezeSecond();

    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    $loan = app(BorrowBook::class)->handle($member, $copy);

    $this->assertDatabaseHas('loans', [
        'id' => $loan->id,
        'user_id' => $member->id,
        'book_copy_id' => $copy->id,
        'renewals' => 0,
        'returned_at' => null,
    ]);

    $stored = $loan->fresh();

    expect($stored->borrowed_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($stored->due_at->toDateTimeString())->toBe(now()->addDays(14)->toDateTimeString())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
});

test('borrowing a copy that is on loan is refused', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->onLoan()->create();

    expect(fn () => app(BorrowBook::class)->handle($member, $copy))
        ->toThrow(CopyNotAvailable::class, 'This copy is not available to borrow.');

    expectNothingWasBorrowed($copy, CopyStatus::OnLoan);
});

test('borrowing a copy that is lost or on hold is refused', function (string $state) {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->{$state}()->create();
    $status = $copy->status;

    expect(fn () => app(BorrowBook::class)->handle($member, $copy))
        ->toThrow(CopyNotAvailable::class);

    expectNothingWasBorrowed($copy, $status);
})->with(['lost', 'onHold']);

test('a member who already has 3 active loans is refused', function () {
    $member = User::factory()->create();
    Loan::factory()->for($member)->active()->count(3)->create();
    $copy = BookCopy::factory()->available()->create();

    expect(fn () => app(BorrowBook::class)->handle($member, $copy))
        ->toThrow(BorrowLimitReached::class, 'You already have 3 books on loan. Please return one before borrowing another.');

    expect($member->loans()->count())->toBe(3);
    expectNothingWasBorrowed($copy, CopyStatus::Available);
});

test('a member with 2 active loans and 3 returned ones can still borrow', function () {
    $member = User::factory()->create();
    $oldCopy = BookCopy::factory()->create();
    Loan::factory()->for($member)->for($oldCopy, 'bookCopy')->active()->count(2)->create();
    Loan::factory()->for($member)->for($oldCopy, 'bookCopy')->returned()->count(3)->create();
    $copy = BookCopy::factory()->available()->create();

    $loan = app(BorrowBook::class)->handle($member, $copy);

    expect($loan->exists)->toBeTrue()
        ->and($member->loans()->whereNull('returned_at')->count())->toBe(3);
});

test('a member with an overdue loan is refused', function () {
    $member = User::factory()->create();
    Loan::factory()->for($member)->overdue()->create();
    $copy = BookCopy::factory()->available()->create();

    expect(fn () => app(BorrowBook::class)->handle($member, $copy))
        ->toThrow(MemberHasOverdueLoan::class, 'You have an overdue book. Please return it before borrowing another.');

    expect($member->loans()->count())->toBe(1);
    expectNothingWasBorrowed($copy, CopyStatus::Available);
});

test('a loan that was returned late does not count as overdue', function () {
    $member = User::factory()->create();
    Loan::factory()->for($member)->returned()->create();
    $copy = BookCopy::factory()->available()->create();

    expect(app(BorrowBook::class)->handle($member, $copy)->exists)->toBeTrue();
});

test('a member with an unpaid fine is refused', function () {
    $member = User::factory()->create();
    $returnedLoan = Loan::factory()->for($member)->returned()->create();
    Fine::factory()->for($returnedLoan)->unpaid()->create();
    $copy = BookCopy::factory()->available()->create();

    expect(fn () => app(BorrowBook::class)->handle($member, $copy))
        ->toThrow(MemberHasUnpaidFine::class, 'You have an unpaid fine. Please pay it before borrowing another book.');

    expect($member->loans()->count())->toBe(1);
    expectNothingWasBorrowed($copy, CopyStatus::Available);
});

test('a member with a paid fine and no overdue loans can still borrow', function () {
    $member = User::factory()->create();
    $returnedLoan = Loan::factory()->for($member)->returned()->create();
    Fine::factory()->for($returnedLoan)->paid()->create();
    $copy = BookCopy::factory()->available()->create();

    $loan = app(BorrowBook::class)->handle($member, $copy);

    expect($loan->exists)->toBeTrue()
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
});

test('another member unpaid fine does not stop this member borrowing', function () {
    $member = User::factory()->create();
    $otherMember = User::factory()->create();
    Fine::factory()->for(Loan::factory()->for($otherMember)->returned())->unpaid()->create();
    $copy = BookCopy::factory()->available()->create();

    expect(app(BorrowBook::class)->handle($member, $copy)->exists)->toBeTrue();
});

test('a copy held for another member is refused', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->onHold()->create();
    $holder = Reservation::factory()->holding($copy)->create();

    expect(fn () => app(BorrowBook::class)->handle($member, $copy))
        ->toThrow(CopyOnHoldForAnother::class, 'This copy is being held for another member.');

    expectNothingWasBorrowed($copy, CopyStatus::OnHold);
    expect($holder->fresh()->status)->toBe(ReservationStatus::Ready);
});

test('a copy still marked available is refused when a ready reservation names it for someone else', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();
    Reservation::factory()->holding($copy)->create();

    expect(fn () => app(BorrowBook::class)->handle($member, $copy))
        ->toThrow(CopyOnHoldForAnother::class);

    expectNothingWasBorrowed($copy, CopyStatus::Available);
});

test('the member a copy is held for collects it, and the reservation is fulfilled', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->onHold()->create();
    $reservation = Reservation::factory()->for($member)->holding($copy)->create();

    $loan = app(BorrowBook::class)->handle($member, $copy);

    expect($loan->user_id)->toBe($member->id)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Fulfilled);
});

test('a hold that has already ended no longer keeps the copy from anyone', function (ReservationStatus $ended) {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();
    Reservation::factory()->holding($copy)->create(['status' => $ended]);

    expect(app(BorrowBook::class)->handle($member, $copy)->exists)->toBeTrue();
})->with([
    'expired' => ReservationStatus::Expired,
    'cancelled' => ReservationStatus::Cancelled,
    'fulfilled' => ReservationStatus::Fulfilled,
]);

test('two holds on the same book each belong to their own copy', function () {
    $book = Book::factory()->create();
    $copyForAnna = BookCopy::factory()->for($book)->onHold()->create();
    $copyForBen = BookCopy::factory()->for($book)->onHold()->create();
    $anna = User::factory()->create();
    $ben = User::factory()->create();
    $annasHold = Reservation::factory()->for($anna)->holding($copyForAnna)->create();
    $bensHold = Reservation::factory()->for($ben)->holding($copyForBen)->create();

    // Neither can take the other's copy.
    expect(fn () => app(BorrowBook::class)->handle($anna, $copyForBen))
        ->toThrow(CopyOnHoldForAnother::class)
        ->and(fn () => app(BorrowBook::class)->handle($ben, $copyForAnna))
        ->toThrow(CopyOnHoldForAnother::class);

    // Each can take their own, and doing so leaves the other hold untouched.
    app(BorrowBook::class)->handle($anna, $copyForAnna);

    expect($annasHold->fresh()->status)->toBe(ReservationStatus::Fulfilled)
        ->and($bensHold->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($copyForBen->fresh()->status)->toBe(CopyStatus::OnHold);

    app(BorrowBook::class)->handle($ben, $copyForBen);

    expect($bensHold->fresh()->status)->toBe(ReservationStatus::Fulfilled);
});

test('a hold on another copy of the same book does not keep this copy from a member', function () {
    $member = User::factory()->create();
    $book = Book::factory()->create();
    $heldCopy = BookCopy::factory()->for($book)->onHold()->create();
    $shelfCopy = BookCopy::factory()->for($book)->available()->create();
    Reservation::factory()->holding($heldCopy)->create();

    expect(app(BorrowBook::class)->handle($member, $shelfCopy)->exists)->toBeTrue();
});

test('a ready reservation for a different book does not hold this copy', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();
    Reservation::factory()->for(Book::factory())->ready()->create();

    expect(app(BorrowBook::class)->handle($member, $copy)->exists)->toBeTrue();
});

test('a waiting reservation for the same book does not hold the copy', function () {
    $member = User::factory()->create();
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->for($book)->available()->create();
    Reservation::factory()->for($book)->waiting()->create();

    expect(app(BorrowBook::class)->handle($member, $copy)->exists)->toBeTrue();
});

test('borrowing marks only the reservations that this loan satisfies as fulfilled', function () {
    $member = User::factory()->create();
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->for($book)->available()->create();
    $otherHeldCopy = BookCopy::factory()->for($book)->onHold()->create();

    $mine = Reservation::factory()->for($book)->for($member)->waiting()->create();
    $myHoldOnAnotherCopy = Reservation::factory()->for($member)->holding($otherHeldCopy)->create();
    $mineForAnotherBook = Reservation::factory()->for(Book::factory())->for($member)->waiting()->create();
    $someoneElsesWaiting = Reservation::factory()->for($book)->waiting()->create();

    app(BorrowBook::class)->handle($member, $copy);

    expect($mine->fresh()->status)->toBe(ReservationStatus::Fulfilled)
        ->and($myHoldOnAnotherCopy->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($mineForAnotherBook->fresh()->status)->toBe(ReservationStatus::Waiting)
        ->and($someoneElsesWaiting->fresh()->status)->toBe(ReservationStatus::Waiting);
});

test('a waiting reservation of the borrower is also marked fulfilled', function () {
    $member = User::factory()->create();
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->for($book)->available()->create();
    $reservation = Reservation::factory()->for($book)->for($member)->waiting()->create();

    app(BorrowBook::class)->handle($member, $copy);

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Fulfilled);
});

test('the loan is rolled back when a later write in the same transaction fails', function () {
    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    // The loan row is written before the copy is updated, so failing the copy
    // update proves the loan was inside the transaction and was undone.
    BookCopy::updating(fn () => throw new RuntimeException('the copy could not be saved'));

    expect(fn () => app(BorrowBook::class)->handle($member, $copy))
        ->toThrow(RuntimeException::class, 'the copy could not be saved');

    expectNothingWasBorrowed($copy, CopyStatus::Available);
});

test('a refusal speaks the language of the member, not of the request', function () {
    $filipino = User::factory()->filipino()->create();
    $english = User::factory()->create();
    $copy = BookCopy::factory()->onLoan()->create();

    expect(fn () => app(BorrowBook::class)->handle($filipino, $copy))
        ->toThrow(CopyNotAvailable::class, 'Hindi maaaring hiramin ang kopyang ito sa ngayon.');

    app()->setLocale('fil');

    expect(fn () => app(BorrowBook::class)->handle($english, $copy))
        ->toThrow(CopyNotAvailable::class, 'This copy is not available to borrow.');
});

test('the borrow limit message carries the limit in Filipino', function () {
    $member = User::factory()->filipino()->create();
    Loan::factory()->for($member)->active()->count(3)->create();
    $copy = BookCopy::factory()->available()->create();

    expect(fn () => app(BorrowBook::class)->handle($member, $copy))
        ->toThrow(BorrowLimitReached::class, 'Mayroon ka nang 3 aklat na hiniram. Isauli muna ang isa bago manghiram ng iba.');
});

/**
 * Assert a refused borrow left the database exactly as it found it.
 */
function expectNothingWasBorrowed(BookCopy $copy, CopyStatus $expectedStatus): void
{
    expect(Loan::query()->where('book_copy_id', $copy->id)->count())->toBe(0)
        ->and($copy->fresh()->status)->toBe($expectedStatus)
        ->and(Reservation::query()->where('status', ReservationStatus::Fulfilled)->count())->toBe(0);
}
