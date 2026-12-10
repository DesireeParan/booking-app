<?php

use App\Actions\BorrowBook;
use App\Actions\ReturnBook;
use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\CopyCannotBeReturned;
use App\Exceptions\CopyOnHoldForAnother;
use App\Exceptions\CopyRecordInconsistent;
use App\Exceptions\LoanAlreadyReturned;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\CatalogueSeeder;
use Database\Seeders\CirculationSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A copy that is out on loan, due the given time from now (negative means it
 * is already overdue by that much).
 *
 * @param  array<string, mixed>  $copyState
 */
function copyOutOnLoan(string $due = '+5 days', array $copyState = [], ?Book $book = null): Loan
{
    $copy = BookCopy::factory()->onLoan()->create(array_filter([
        'book_id' => $book?->id,
        ...$copyState,
    ]));

    return Loan::factory()->for($copy, 'bookCopy')->create([
        'borrowed_at' => now()->modify('-30 days'),
        'due_at' => now()->modify($due),
    ]);
}

test('an on-time return sets returned_at, frees the copy and creates no fine', function () {
    $this->freezeSecond();

    $loan = copyOutOnLoan('+2 days');
    $staff = User::factory()->librarian()->create();

    $returned = app(ReturnBook::class)->handle($loan, $staff);

    expect($returned->returned_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($loan->fresh()->returned_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::Available)
        ->and(Fine::query()->count())->toBe(0);
});

test('a return exactly on the due date creates no fine', function () {
    $this->freezeSecond();

    $loan = copyOutOnLoan('+0 days');

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect(Fine::query()->count())->toBe(0);
});

test('a 5-day-late return creates a fine of exactly 50', function () {
    $this->freezeSecond();

    $loan = copyOutOnLoan('-5 days');

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    $fine = Fine::query()->sole();

    expect($fine->loan_id)->toBe($loan->id)
        ->and($fine->amount)->toBe('50.00')
        ->and($fine->paid_at)->toBeNull()
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::Available);
});

/**
 * A wall-clock time on the library's calendar, as the UTC string the database
 * and the rest of the code deal in.
 */
function manilaTime(string $local): string
{
    return CarbonImmutable::parse($local, 'Asia/Manila')->utc()->toDateTimeString();
}

test('days late are calendar days on the library clock, not 24-hour blocks', function (string $due, string $returnedAt, int $expectedFine) {
    $this->travelTo(CarbonImmutable::parse(manilaTime($returnedAt), 'UTC'));

    $loan = copyOutOnLoan(manilaTime($due));

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect((int) Fine::query()->sum('amount'))->toBe($expectedFine);
})->with([
    // Times are Manila wall-clock times. 2026-03-09 is a Monday.
    'due Monday, back later on Monday is not late' => ['2026-03-09 09:00:00', '2026-03-09 23:59:59', 0],
    'due Monday night, back 2 seconds later on Tuesday is 1 day' => ['2026-03-09 23:59:59', '2026-03-10 00:00:01', 10],
    'due Monday morning, back Tuesday evening is 1 day' => ['2026-03-09 09:00:00', '2026-03-10 17:00:00', 10],
    'due Monday, back at the very end of Tuesday is still 1 day' => ['2026-03-09 00:00:00', '2026-03-10 23:59:59', 10],
    'due Monday, back first thing Wednesday is 2 days' => ['2026-03-09 17:00:00', '2026-03-11 00:00:01', 20],
    'less than 5 full days later but on the 5th date is 5 days' => ['2026-03-09 17:00:00', '2026-03-14 08:00:00', 50],
    // 07:00 Tuesday in Manila is 23:00 Monday in UTC. By the library's own
    // calendar it is already Tuesday.
    'due Monday, back 7am Tuesday Manila time is 1 day' => ['2026-03-09 18:00:00', '2026-03-10 07:00:00', 10],
]);

test('the library timezone, not UTC, decides which day a return falls on', function (string $libraryTimezone, int $expectedFine) {
    // Due 18:00 Monday Manila; back 07:00 Tuesday Manila (= 23:00 Monday UTC).
    $this->travelTo(CarbonImmutable::parse(manilaTime('2026-03-10 07:00:00'), 'UTC'));
    $loan = copyOutOnLoan(manilaTime('2026-03-09 18:00:00'));

    config(['library.timezone' => $libraryTimezone]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect((int) Fine::query()->sum('amount'))->toBe($expectedFine);
})->with([
    'counted on the Manila calendar it is Tuesday, 1 day late' => ['Asia/Manila', 10],
    'counted on UTC it would still be Monday, on time' => ['UTC', 0],
]);

test('the application timezone has no effect on the fine', function (string $appTimezone, string $due, string $returnedAt, int $expectedFine) {
    $this->travelTo(CarbonImmutable::parse(manilaTime($returnedAt), 'UTC'));
    $loan = copyOutOnLoan(manilaTime($due));

    config(['app.timezone' => $appTimezone]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect((int) Fine::query()->sum('amount'))->toBe($expectedFine);
})->with(function () {
    $scenarios = [
        'crossed Manila midnight but not UTC midnight' => ['2026-03-09 18:00:00', '2026-03-10 07:00:00', 10],
        'same Manila day, though already the next UTC day' => ['2026-03-09 05:00:00', '2026-03-09 23:30:00', 0],
    ];

    foreach (['UTC', 'Asia/Manila', 'America/Los_Angeles', 'Pacific/Kiritimati'] as $appTimezone) {
        foreach ($scenarios as $name => [$due, $returnedAt, $fine]) {
            yield "{$name} with app.timezone {$appTimezone}" => [$appTimezone, $due, $returnedAt, $fine];
        }
    }
});

test('the library is on the Manila calendar and the application stores UTC', function () {
    expect(config('library.timezone'))->toBe('Asia/Manila')
        ->and(config('app.timezone'))->toBe('UTC');
});

test('a very late return is capped at the book replacement cost', function () {
    $this->freezeSecond();

    $book = Book::factory()->create(['replacement_cost' => 120]);
    $loan = copyOutOnLoan('-30 days', book: $book);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    // 30 days at 10 a day would be 300.
    expect(Fine::query()->sole()->amount)->toBe('120.00');
});

test('a book own replacement cost always wins over the configured default', function () {
    $this->freezeSecond();
    config(['library.default_replacement_cost' => 500]);

    $book = Book::factory()->create(['replacement_cost' => 2000]);
    $loan = copyOutOnLoan('-300 days', book: $book);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    // 300 days at 10 a day is 3000: capped at the book's own 2000, not at the
    // default 500, and not left uncapped.
    expect(Fine::query()->sole()->amount)->toBe('2000.00');
});

test('a book with no replacement cost is capped at the configured default', function () {
    $this->freezeSecond();
    config(['library.default_replacement_cost' => 200]);

    $book = Book::factory()->create(['replacement_cost' => null]);
    $loan = copyOutOnLoan('-90 days', book: $book);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect(Fine::query()->sole()->amount)->toBe('200.00');
});

test('returning an already-returned loan is refused and changes nothing', function () {
    $this->freezeSecond();

    $loan = Loan::factory()->returned()->create();
    $copy = $loan->bookCopy;
    $copy->update(['status' => CopyStatus::OnLoan]);
    $returnedAt = $loan->returned_at->toDateTimeString();

    expect(fn () => app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create()))
        ->toThrow(LoanAlreadyReturned::class, 'This loan has already been returned.');

    expect($loan->fresh()->returned_at->toDateTimeString())->toBe($returnedAt)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and(Fine::query()->count())->toBe(0);
});

test('a stale loan model that still says not returned is refused because the loan is re-read', function () {
    $loan = copyOutOnLoan('-5 days');
    $stale = Loan::query()->findOrFail($loan->id);
    $staff = User::factory()->librarian()->create();

    app(ReturnBook::class)->handle($loan, $staff);

    expect($stale->returned_at)->toBeNull();

    expect(fn () => app(ReturnBook::class)->handle($stale, $staff))
        ->toThrow(LoanAlreadyReturned::class);

    expect(Fine::query()->count())->toBe(1);
});

test('the refusal is written in the language of the staff member', function () {
    $loan = Loan::factory()->returned()->create();

    expect(fn () => app(ReturnBook::class)->handle($loan, User::factory()->librarian()->filipino()->create()))
        ->toThrow(LoanAlreadyReturned::class, 'Naisauli na ang hiram na ito.');
});

test('a lost or damaged copy is refused and left exactly as it was', function (CopyStatus $status) {
    $this->freezeSecond();

    $book = Book::factory()->create();
    $loan = copyOutOnLoan('-5 days', ['status' => $status], $book);
    $waiting = Reservation::factory()->waiting()->create(['book_id' => $book->id]);

    expect(fn () => app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create()))
        ->toThrow(CopyCannotBeReturned::class);

    expect($loan->fresh()->returned_at)->toBeNull()
        ->and($loan->bookCopy->fresh()->status)->toBe($status)
        ->and(Fine::query()->count())->toBe(0)
        ->and($waiting->fresh()->status)->toBe(ReservationStatus::Waiting);
})->with([
    'lost' => CopyStatus::Lost,
    'damaged' => CopyStatus::Damaged,
]);

test('a copy with a waiting reservation promotes the oldest one and goes on hold', function () {
    $this->freezeSecond();

    $book = Book::factory()->create();
    $loan = copyOutOnLoan(book: $book);
    $copy = $loan->bookCopy;
    $oldest = Reservation::factory()->waiting()->create(['book_id' => $book->id]);
    Reservation::factory()->waiting()->create(['book_id' => $book->id]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    $oldest->refresh();

    expect($oldest->status)->toBe(ReservationStatus::Ready)
        ->and($oldest->copy_id)->toBe($copy->id)
        ->and($oldest->notified_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($oldest->expires_at->toDateTimeString())->toBe(now()->addDays(3)->toDateTimeString())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
});

test('the hold lasts as many days as the config says', function () {
    $this->freezeSecond();
    config(['library.hold_days' => 7]);

    $book = Book::factory()->create();
    $loan = copyOutOnLoan(book: $book);
    $reservation = Reservation::factory()->waiting()->create(['book_id' => $book->id]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect($reservation->fresh()->expires_at->toDateTimeString())->toBe(now()->addDays(7)->toDateTimeString());
});

test('with three waiting reservations only the first is promoted', function () {
    $book = Book::factory()->create();
    $loan = copyOutOnLoan(book: $book);
    [$first, $second, $third] = Reservation::factory()->waiting()->count(3)->create(['book_id' => $book->id]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect($first->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($second->fresh()->status)->toBe(ReservationStatus::Waiting)
        ->and($second->fresh()->copy_id)->toBeNull()
        ->and($third->fresh()->status)->toBe(ReservationStatus::Waiting)
        ->and($third->fresh()->copy_id)->toBeNull();
});

test('reservations that are not waiting, or are for another book, are not promoted', function () {
    $book = Book::factory()->create();
    $loan = copyOutOnLoan(book: $book);

    $cancelled = Reservation::factory()->create(['book_id' => $book->id, 'status' => ReservationStatus::Cancelled]);
    $expired = Reservation::factory()->create(['book_id' => $book->id, 'status' => ReservationStatus::Expired]);
    $otherBook = Reservation::factory()->waiting()->create();
    $waiting = Reservation::factory()->waiting()->create(['book_id' => $book->id]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect($waiting->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($cancelled->fresh()->status)->toBe(ReservationStatus::Cancelled)
        ->and($expired->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($otherBook->fresh()->status)->toBe(ReservationStatus::Waiting);
});

test('with no reservations the copy becomes available', function () {
    $loan = copyOutOnLoan();

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect($loan->bookCopy->fresh()->status)->toBe(CopyStatus::Available)
        ->and(Reservation::query()->count())->toBe(0);
});

test('a late return of a reserved copy both charges the fine and promotes the reservation', function () {
    $book = Book::factory()->create();
    $loan = copyOutOnLoan('-5 days', book: $book);
    $reservation = Reservation::factory()->waiting()->create(['book_id' => $book->id]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect(Fine::query()->sole()->amount)->toBe('50.00')
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::OnHold);
});

test('the member whose reservation was promoted can borrow the held copy', function () {
    $book = Book::factory()->create();
    $loan = copyOutOnLoan(book: $book);
    $holder = User::factory()->create();
    $reservation = Reservation::factory()->waiting()->for($holder)->create(['book_id' => $book->id]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    $copy = $loan->bookCopy->fresh();
    $newLoan = app(BorrowBook::class)->handle($holder, $copy);

    expect($newLoan->user_id)->toBe($holder->id)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Fulfilled);
});

test('a member who is not the holder cannot borrow the held copy', function () {
    $book = Book::factory()->create();
    $loan = copyOutOnLoan(book: $book);
    $holder = User::factory()->create();
    $reservation = Reservation::factory()->waiting()->for($holder)->create(['book_id' => $book->id]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    $copy = $loan->bookCopy->fresh();

    expect(fn () => app(BorrowBook::class)->handle(User::factory()->create(), $copy))
        ->toThrow(CopyOnHoldForAnother::class);

    expect($copy->fresh()->status)->toBe(CopyStatus::OnHold)
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and(Loan::query()->whereNull('returned_at')->count())->toBe(0);
});

test('the whole return rolls back when a later step fails', function () {
    $book = Book::factory()->create();
    $loan = copyOutOnLoan('-5 days', book: $book);
    $reservation = Reservation::factory()->waiting()->create(['book_id' => $book->id]);

    // The copy is the last thing the action writes, after the fine has been
    // created and the reservation promoted.
    BookCopy::updating(function (): void {
        throw new RuntimeException('Simulated failure after the fine was created.');
    });

    expect(fn () => app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create()))
        ->toThrow(RuntimeException::class, 'Simulated failure');

    $reservation->refresh();

    expect(Fine::query()->count())->toBe(0)
        ->and($loan->fresh()->returned_at)->toBeNull()
        ->and($reservation->status)->toBe(ReservationStatus::Waiting)
        ->and($reservation->copy_id)->toBeNull()
        ->and($reservation->notified_at)->toBeNull()
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::OnLoan);
});

test('a loan that is open while its copy is recorded as available or on hold is refused, not overwritten', function (CopyStatus $status) {
    $this->freezeSecond();

    $book = Book::factory()->create();
    $loan = copyOutOnLoan('-5 days', ['status' => $status], $book);
    $waiting = Reservation::factory()->waiting()->create(['book_id' => $book->id]);

    expect(fn () => app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create()))
        ->toThrow(CopyRecordInconsistent::class, 'The records disagree');

    expect($loan->fresh()->returned_at)->toBeNull()
        ->and($loan->bookCopy->fresh()->status)->toBe($status)
        ->and(Fine::query()->count())->toBe(0)
        ->and($waiting->fresh()->status)->toBe(ReservationStatus::Waiting);
})->with([
    'available' => CopyStatus::Available,
    'on hold' => CopyStatus::OnHold,
]);

test('the inconsistent-records refusal is written in the language of the staff member', function () {
    $loan = copyOutOnLoan('+2 days', ['status' => CopyStatus::Available]);

    expect(fn () => app(ReturnBook::class)->handle($loan, User::factory()->librarian()->filipino()->create()))
        ->toThrow(CopyRecordInconsistent::class, 'Hindi magkatugma ang mga talaan');
});

test('the database itself rejects a second fine for the same loan', function () {
    $loan = Loan::factory()->returned()->create();

    Fine::factory()->for($loan)->unpaid()->create();

    // A savepoint, so Postgres lets the test keep querying after the error.
    expect(fn () => DB::transaction(fn () => Fine::factory()->for($loan)->paid()->create()))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(Fine::query()->count())->toBe(1);
});

test('the seeded fines use the configured daily rate', function () {
    config(['library.fine_per_day' => 7]);

    $this->seed([UserSeeder::class, CatalogueSeeder::class, CirculationSeeder::class]);

    $amounts = Fine::query()->pluck('amount')->map(fn ($amount) => (float) $amount);

    expect($amounts)->not->toBeEmpty()
        ->and($amounts->every(fn (float $amount) => fmod($amount, 7.0) === 0.0))->toBeTrue()
        ->and($amounts)->toContain(14.0);
});

test('every seeded fine equals what ReturnBook charges for the same dates', function (int $cap, array $expectedAmounts) {
    $this->freezeSecond();
    $seededAt = now();

    // A rate and a fallback cap that differ from the defaults, so the seeded
    // fines are only right if they went through the real rule, cap included.
    // The overdue loan is 6 days late (42 at a rate of 7) and the returned
    // one 2 days late (14).
    config(['library.fine_per_day' => 7, 'library.default_replacement_cost' => $cap]);

    $this->seed([UserSeeder::class, CatalogueSeeder::class, CirculationSeeder::class]);

    $seededFines = Fine::query()->with('loan.bookCopy.book')->get();

    expect($seededFines->map(fn (Fine $fine) => (float) $fine->amount)->sort()->values()->all())->toBe($expectedAmounts);

    foreach ($seededFines as $seeded) {
        $original = $seeded->loan;

        // The same dates and the same book on a fresh open loan, returned at
        // the moment the seeded loan was (or, if still out, now).
        $equivalent = Loan::factory()
            ->for(BookCopy::factory()->onLoan()->for($original->bookCopy->book), 'bookCopy')
            ->create(['borrowed_at' => $original->borrowed_at, 'due_at' => $original->due_at]);

        $this->travelTo($original->returned_at ?? $seededAt);

        app(ReturnBook::class)->handle($equivalent, User::factory()->librarian()->create());

        expect($equivalent->fine()->sole()->amount)->toBe($seeded->amount);
    }
})->with([
    'cap above one fine: 14 and 30' => [30, [14.0, 30.0]],
    'cap below both fines: 10 and 10' => [10, [10.0, 10.0]],
]);

test('a reservation claimed by somebody else between the read and the update is skipped, not returned as promoted', function () {
    // PromoteNextReservation reads the longest-waiting reservation, then
    // claims it with an UPDATE that only matches while it is still `waiting`.
    // The two are deliberately not one statement, so the gap between them is
    // real: another promotion of the same book can take that member first.
    //
    // The claim is believed only when the UPDATE actually changed a row. This
    // reproduces the race inside one process: the moment the next member has
    // been read and is about to be claimed, "somebody else" promotes them for
    // a different copy, so the UPDATE matches nothing and the loop must move
    // on to the member genuinely next in line.
    //
    // Without the row-count check the action would report the stolen member
    // as promoted for this copy while the database has them held by another,
    // and the member actually next in line would be skipped entirely.
    $this->freezeSecond();

    $book = Book::factory()->create();
    $loan = copyOutOnLoan(book: $book);
    $copy = $loan->bookCopy;

    $first = Reservation::factory()->waiting()->create(['book_id' => $book->id]);
    $second = Reservation::factory()->waiting()->create(['book_id' => $book->id]);

    // Another copy of the same book, standing in for the competing promotion.
    $otherCopy = BookCopy::factory()->onHold()->for($book)->create();

    $stolen = false;

    // Hooked on the read of $first itself, which fires in the gap between the
    // action reading it and claiming it. A model event rather than a query
    // listener: it names the row it fires for, so the steal cannot land on
    // some other reservations query, and it is torn down with the test.
    Reservation::retrieved(function (Reservation $retrieved) use ($first, $otherCopy, &$stolen): void {
        if ($stolen || ! $retrieved->is($first)) {
            return;
        }

        $stolen = true;

        // Claim $first for the other copy, exactly as a parallel promotion would.
        Reservation::query()->whereKey($first->getKey())->update([
            'status' => ReservationStatus::Ready,
            'copy_id' => $otherCopy->getKey(),
            'expires_at' => now()->addDays((int) config('library.hold_days')),
        ]);
    });

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect($stolen)->toBeTrue('the promotion read was never seen, so no race was simulated');

    // $first keeps the copy it was stolen for; it was never handed this one.
    expect($first->fresh()->copy_id)->toBe($otherCopy->getKey())
        // $second is the one this copy goes to.
        ->and($second->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($second->fresh()->copy_id)->toBe($copy->getKey())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
});

test('the member waiting on the very first reservation row is promoted, not skipped', function () {
    // The promotion loop starts from "no reservation tried yet" and looks for
    // ids above that mark. The mark therefore has to start below every real
    // id, and reservation ids start at 1.
    //
    // Ordinarily the suite never sees id 1: the tables are not reset between
    // tests, so the sequence has long since moved on and a starting mark of 1
    // would be indistinguishable from a correct 0. On a freshly migrated
    // database -- a new deployment's first return -- it is the difference
    // between promoting the only member in the queue and silently shelving
    // the copy over their head.
    //
    // The row is given id 1 explicitly so the boundary is tested wherever the
    // sequence happens to be.
    $this->freezeSecond();

    $book = Book::factory()->create();
    $loan = copyOutOnLoan(book: $book);
    $copy = $loan->bookCopy;

    $onlyInQueue = Reservation::factory()->waiting()->create([
        'id' => 1,
        'book_id' => $book->id,
    ]);

    expect($onlyInQueue->getKey())->toBe(1);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect($onlyInQueue->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($onlyInQueue->fresh()->copy_id)->toBe($copy->getKey())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
});
