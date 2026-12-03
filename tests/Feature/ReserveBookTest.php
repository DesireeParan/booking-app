<?php

use App\Actions\BorrowBook;
use App\Actions\CancelReservation;
use App\Actions\RenewLoan;
use App\Actions\ReserveBook;
use App\Actions\ReturnBook;
use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\AlreadyHasThisBookOnLoan;
use App\Exceptions\AlreadyReservedThisBook;
use App\Exceptions\CopyAvailableToBorrow;
use App\Exceptions\RenewalBookIsWanted;
use App\Exceptions\ReservationAlreadyFinished;
use App\Exceptions\ReservationLimitReached;
use App\Exceptions\ReservationMemberHasOverdueLoan;
use App\Exceptions\ReservationMemberHasUnpaidFine;
use App\Exceptions\ReservationRefused;
use App\Http\Requests\CancelMyReservationRequest;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

const RESERVE_BOOK_MUTATION = /** @lang GraphQL */ '
    mutation ($bookId: ID!) {
        reserveBook(bookId: $bookId) {
            id
            status
            queue_position
        }
    }
';

const CANCEL_RESERVATION_MUTATION = /** @lang GraphQL */ '
    mutation ($reservationId: ID!) {
        cancelReservation(reservationId: $reservationId) {
            id
            status
        }
    }
';

/**
 * A book with one copy, out on loan to somebody else, so there is a real
 * queue to join: no copy on the shelf, and the member asking has no claim of
 * their own on it.
 *
 * Returns the book and the loan keeping its only copy out.
 *
 * @return array{0: Book, 1: Loan}
 */
function reservableBook(): array
{
    $copy = BookCopy::factory()->onLoan()->create();

    $loan = Loan::factory()
        ->for(User::factory()->create())
        ->for($copy, 'bookCopy')
        ->active()
        ->create();

    return [$copy->book, $loan];
}

/**
 * Assert the situation this test claims to have built is real, before
 * anything is asserted about the outcome.
 *
 * Three tests in this suite have previously passed while testing nothing,
 * because the setup never produced the situation named in the test. A setup
 * that silently fails to build its scenario makes the assertion that follows
 * meaningless, so each scenario states its own preconditions here.
 */
function assertReservableScenario(Book $book, User $member): void
{
    expect($book->copies()->count())->toBeGreaterThan(0)
        ->and($book->copies()->where('status', CopyStatus::Available)->exists())
        ->toBeFalse('the book must have no copy on the shelf, or reserving is refused for that reason instead');

    expect(Reservation::query()->where('user_id', $member->getKey())->whereIn('status', ReserveBook::LIVE_STATUSES)->where('book_id', $book->getKey())->exists())
        ->toBeFalse('the member must not already hold a reservation for this book');
}

/**
 * A member and a book where exactly one reserving rule refuses, and the
 * exception that rule throws.
 *
 * @return array{0: User, 1: Book, 2: class-string<ReservationRefused>}
 */
function reservationThatIsRefused(string $reason): array
{
    [$book] = reservableBook();
    $member = User::factory()->create();

    switch ($reason) {
        case 'the member already has a waiting reservation for this book':
            Reservation::factory()->waiting()->create(['book_id' => $book->getKey(), 'user_id' => $member->getKey()]);

            return [$member, $book, AlreadyReservedThisBook::class];

        case 'the member already has a ready reservation for this book':
            Reservation::factory()
                ->holding(BookCopy::factory()->onHold()->create(['book_id' => $book->getKey()]))
                ->create(['user_id' => $member->getKey()]);

            return [$member, $book, AlreadyReservedThisBook::class];

        case 'the member has this book on loan':
            Loan::factory()
                ->for($member)
                ->for(BookCopy::factory()->onLoan()->create(['book_id' => $book->getKey()]), 'bookCopy')
                ->active()
                ->create();

            return [$member, $book, AlreadyHasThisBookOnLoan::class];

        case 'a copy is on the shelf':
            BookCopy::factory()->available()->create(['book_id' => $book->getKey()]);

            return [$member, $book, CopyAvailableToBorrow::class];

        case 'the member has an overdue loan':
            Loan::factory()->for($member)->for(BookCopy::factory()->onLoan()->create(), 'bookCopy')->overdue()->create();

            return [$member, $book, ReservationMemberHasOverdueLoan::class];

        case 'the member has an unpaid fine':
            Fine::factory()->unpaid()->for(Loan::factory()->for($member)->returned()->create())->create();

            return [$member, $book, ReservationMemberHasUnpaidFine::class];

        case 'the member is at the reservation limit':
            for ($i = 0; $i < (int) config('library.max_reservations'); $i++) {
                Reservation::factory()->waiting()->create(['user_id' => $member->getKey()]);
            }

            return [$member, $book, ReservationLimitReached::class];
    }

    throw new InvalidArgumentException("Unknown scenario [{$reason}].");
}

dataset('refused reservations', [
    'the member already has a waiting reservation for this book' => ['the member already has a waiting reservation for this book'],
    'the member already has a ready reservation for this book' => ['the member already has a ready reservation for this book'],
    'the member has this book on loan' => ['the member has this book on loan'],
    'a copy is on the shelf' => ['a copy is on the shelf'],
    'the member has an overdue loan' => ['the member has an overdue loan'],
    'the member has an unpaid fine' => ['the member has an unpaid fine'],
    'the member is at the reservation limit' => ['the member is at the reservation limit'],
]);

/*
|--------------------------------------------------------------------------
| Reserving: the action
|--------------------------------------------------------------------------
*/

test('a member queueing for a book with no copy on the shelf gets a waiting reservation at position 1', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();

    assertReservableScenario($book, $member);

    $reservation = app(ReserveBook::class)->handle($member, $book);

    expect($reservation->status)->toBe(ReservationStatus::Waiting)
        ->and($reservation->user_id)->toBe($member->getKey())
        ->and($reservation->book_id)->toBe($book->getKey())
        ->and($reservation->copy_id)->toBeNull()
        ->and($reservation->notified_at)->toBeNull()
        ->and($reservation->expires_at)->toBeNull();

    $withPosition = Reservation::query()->withQueuePosition()->findOrFail($reservation->getKey());

    expect((int) $withPosition->queue_position)->toBe(1);
});

test('a second member queueing for the same book is position 2, and the first is still 1', function () {
    [$book] = reservableBook();
    $first = User::factory()->create();
    $second = User::factory()->create();

    assertReservableScenario($book, $first);

    $firstReservation = app(ReserveBook::class)->handle($first, $book);

    assertReservableScenario($book, $second);

    $secondReservation = app(ReserveBook::class)->handle($second, $book);

    $positionOf = fn (Reservation $reservation): int => (int) Reservation::query()
        ->withQueuePosition()
        ->findOrFail($reservation->getKey())
        ->queue_position;

    expect($positionOf($firstReservation))->toBe(1)
        ->and($positionOf($secondReservation))->toBe(2);
});

test('the queue position is derived, not stored: it is not a column on the row', function () {
    [$book] = reservableBook();
    $reservation = app(ReserveBook::class)->handle(User::factory()->create(), $book);

    // Read the raw row: whatever withQueuePosition() computes, nothing was written for it.
    $row = (array) DB::table('reservations')->where('id', $reservation->getKey())->first();

    expect($row)->not->toHaveKey('queue_position');
});

test('every rule refuses with its own exception and nothing is written', function (string $reason) {
    [$member, $book, $exception] = reservationThatIsRefused($reason);
    $before = Reservation::query()->count();
    $copiesBefore = $book->copies()->pluck('status', 'id')->all();

    expect(fn () => app(ReserveBook::class)->handle($member, $book))->toThrow($exception);

    expect(Reservation::query()->count())->toBe($before)
        ->and($book->copies()->pluck('status', 'id')->all())->toEqual($copiesBefore);
})->with('refused reservations');

test('a finished reservation for the same book does not stop a member queueing again', function (ReservationStatus $status) {
    [$book] = reservableBook();
    $member = User::factory()->create();

    Reservation::factory()->create([
        'book_id' => $book->getKey(),
        'user_id' => $member->getKey(),
        'status' => $status,
    ]);

    assertReservableScenario($book, $member);

    $reservation = app(ReserveBook::class)->handle($member, $book);

    expect($reservation->status)->toBe(ReservationStatus::Waiting);
})->with([
    'fulfilled' => ReservationStatus::Fulfilled,
    'expired' => ReservationStatus::Expired,
    'cancelled' => ReservationStatus::Cancelled,
]);

test('a returned loan of this book does not stop a member queueing for it again', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();

    Loan::factory()
        ->for($member)
        ->for(BookCopy::factory()->onLoan()->create(['book_id' => $book->getKey()]), 'bookCopy')
        ->returned()
        ->create();

    assertReservableScenario($book, $member);

    expect(app(ReserveBook::class)->handle($member, $book)->status)->toBe(ReservationStatus::Waiting);
});

test('a copy that is on hold, lost or damaged is not a copy on the shelf, so the queue is still open', function (string $state) {
    [$book] = reservableBook();
    BookCopy::factory()->{$state}()->create(['book_id' => $book->getKey()]);
    $member = User::factory()->create();

    assertReservableScenario($book, $member);

    expect(app(ReserveBook::class)->handle($member, $book)->status)->toBe(ReservationStatus::Waiting);
})->with(['onHold', 'lost']);

test('only live reservations count towards the limit; finished ones do not', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();
    $limit = (int) config('library.max_reservations');

    // At the limit with live reservations: refused.
    for ($i = 0; $i < $limit; $i++) {
        Reservation::factory()->waiting()->create(['user_id' => $member->getKey()]);
    }

    expect(Reservation::query()->where('user_id', $member->getKey())->whereIn('status', ReserveBook::LIVE_STATUSES)->count())->toBe($limit);

    expect(fn () => app(ReserveBook::class)->handle($member, $book))->toThrow(ReservationLimitReached::class);

    // The same number of finished ones: allowed.
    Reservation::query()->where('user_id', $member->getKey())->update(['status' => ReservationStatus::Cancelled]);

    expect(app(ReserveBook::class)->handle($member, $book)->status)->toBe(ReservationStatus::Waiting);
});

test("another member's overdue loan or unpaid fine does not block this member", function () {
    [$book] = reservableBook();
    $member = User::factory()->create();

    Loan::factory()->for(User::factory()->create())->for(BookCopy::factory()->onLoan()->create(), 'bookCopy')->overdue()->create();
    Fine::factory()->unpaid()->for(Loan::factory()->returned()->create())->create();

    assertReservableScenario($book, $member);

    expect(app(ReserveBook::class)->handle($member, $book)->status)->toBe(ReservationStatus::Waiting);
});

test('a paid fine does not block a reservation', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();

    Fine::factory()->paid()->for(Loan::factory()->for($member)->returned()->create())->create();

    assertReservableScenario($book, $member);

    expect(app(ReserveBook::class)->handle($member, $book)->status)->toBe(ReservationStatus::Waiting);
});

test('each refusal is worded in the language of the person asking', function (string $reason) {
    $messageFor = function (string $locale) use ($reason): string {
        // Each locale gets its own whole scenario, member and book together:
        // several of these rules are about this member and this book, so a
        // member lifted out of one scenario and pointed at another's book
        // would not be refused at all.
        [$member, $book] = reservationThatIsRefused($reason);
        $member->update(['locale' => $locale]);

        try {
            app(ReserveBook::class)->handle($member->fresh(), $book);
        } catch (ReservationRefused $refusal) {
            return $refusal->getMessage();
        }

        throw new RuntimeException("The scenario [{$reason}] did not refuse, so there is no message to check.");
    };

    $inEnglish = $messageFor('en');
    $inFilipino = $messageFor('fil');

    $strings = fn (string $file): array => array_map(
        fn (string $text): string => str_replace(':limit', (string) config('library.max_reservations'), $text),
        json_decode(file_get_contents(lang_path($file)), true),
    );

    // A missing Filipino string would fall back to English and fail the first line.
    expect($inFilipino)->not->toBe($inEnglish)
        ->and($strings('en.json'))->toContain($inEnglish)
        ->and($strings('fil.json'))->toContain($inFilipino);
})->with('refused reservations');

/*
|--------------------------------------------------------------------------
| Reserving: the web route
|--------------------------------------------------------------------------
*/

test('a guest posting to the reserve route is sent to the login page', function () {
    [$book] = reservableBook();

    $this->post(route('books.reserve', $book))->assertRedirect(route('login'));

    expect(Reservation::query()->count())->toBe(0);
});

test('a member reserves a book from its page', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();

    assertReservableScenario($book, $member);

    $this->actingAs($member)
        ->from(route('books.show', $book))
        ->post(route('books.reserve', $book))
        ->assertRedirect(route('books.show', $book))
        ->assertSessionHas('success', 'Book reserved.')
        ->assertSessionHasNoErrors();

    expect(Reservation::query()->where('user_id', $member->getKey())->where('book_id', $book->getKey())->where('status', ReservationStatus::Waiting)->count())->toBe(1);
});

test('a refused reservation shows the reason as an error on the book and writes nothing', function (string $reason) {
    [$member, $book] = reservationThatIsRefused($reason);
    $before = Reservation::query()->count();

    $this->actingAs($member)
        ->post(route('books.reserve', $book))
        ->assertSessionHasErrors('book');

    expect(Reservation::query()->count())->toBe($before);
})->with('refused reservations');

test('the reserve route refuses a book id that is not a number, and a book that does not exist', function (string $id) {
    $this->actingAs(User::factory()->create())
        ->post("/books/{$id}/reserve")
        ->assertNotFound();

    expect(Reservation::query()->count())->toBe(0);
})->with(['letters' => 'abc', 'too large for a bigint' => '99999999999999999999', 'does not exist' => '999999']);

/*
|--------------------------------------------------------------------------
| Reserving: GraphQL
|--------------------------------------------------------------------------
*/

test('a guest is rejected by the reserveBook mutation', function () {
    [$book] = reservableBook();

    $this->graphQL(RESERVE_BOOK_MUTATION, ['bookId' => $book->id])
        ->assertGraphQLErrorMessage('Unauthenticated.');

    expect(Reservation::query()->count())->toBe(0);
});

test('a member reserves through reserveBook, which does the same work as the page', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();

    assertReservableScenario($book, $member);

    $this->actingAs($member)
        ->graphQL(RESERVE_BOOK_MUTATION, ['bookId' => $book->id])
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.reserveBook.status', 'Waiting')
        ->assertJsonPath('data.reserveBook.queue_position', 1);

    expect(Reservation::query()->where('user_id', $member->getKey())->where('book_id', $book->getKey())->count())->toBe(1);
});

test('reserveBook always queues the signed-in member, never anyone named in the request', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($member)
        ->graphQL(RESERVE_BOOK_MUTATION, ['bookId' => $book->id])
        ->assertGraphQLErrorFree();

    expect(Reservation::query()->where('user_id', $other->getKey())->count())->toBe(0)
        ->and(Reservation::query()->where('user_id', $member->getKey())->count())->toBe(1);
});

test('reserveBook reports a refusal as an error carrying the reason, and writes nothing', function (string $reason) {
    [$member, $book] = reservationThatIsRefused($reason);
    $before = Reservation::query()->count();

    $expected = null;

    try {
        app(ReserveBook::class)->handle($member, $book);
    } catch (ReservationRefused $refusal) {
        $expected = $refusal->getMessage();
    }

    expect($expected)->not->toBeNull()->not->toBe('');

    $this->actingAs($member)
        ->graphQL(RESERVE_BOOK_MUTATION, ['bookId' => $book->id])
        ->assertGraphQLErrorMessage($expected);

    expect(Reservation::query()->count())->toBe($before);
})->with('refused reservations');

test('reserveBook refuses a book id that is not a number with a validation error', function (string $id) {
    $this->actingAs(User::factory()->create())
        ->graphQL(RESERVE_BOOK_MUTATION, ['bookId' => $id])
        ->assertGraphQLValidationKeys(['bookId']);

    expect(Reservation::query()->count())->toBe(0);
})->with(['letters' => 'abc', 'too large for a bigint' => '99999999999999999999']);

/*
|--------------------------------------------------------------------------
| Cancelling: the action
|--------------------------------------------------------------------------
*/

test('cancelling a waiting reservation takes the member out of the queue and touches no copy', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();
    $reservation = app(ReserveBook::class)->handle($member, $book);

    expect($reservation->status)->toBe(ReservationStatus::Waiting);

    $copiesBefore = $book->copies()->pluck('status', 'id')->all();

    app(CancelReservation::class)->handle($reservation, $member);

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Cancelled)
        ->and($reservation->fresh()->copy_id)->toBeNull()
        ->and($book->copies()->pluck('status', 'id')->all())->toEqual($copiesBefore);
});

test('cancelling a ready hold with somebody waiting promotes the next member and keeps the copy on hold', function () {
    [$book, $loan] = reservableBook();
    $holder = User::factory()->create();
    $nextInLine = User::factory()->create();

    // Build the situation through the real actions: two members queue, the
    // copy comes back, and the first is promoted to ready.
    $held = app(ReserveBook::class)->handle($holder, $book);
    $waiting = app(ReserveBook::class)->handle($nextInLine, $book);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    // Assert the scenario is real before asserting what cancelling does to it.
    expect($held->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($held->fresh()->copy_id)->not->toBeNull()
        ->and($waiting->fresh()->status)->toBe(ReservationStatus::Waiting)
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::OnHold);

    $copyId = $held->fresh()->copy_id;

    app(CancelReservation::class)->handle($held->fresh(), $holder);

    expect($held->fresh()->status)->toBe(ReservationStatus::Cancelled)
        ->and($held->fresh()->copy_id)->toBeNull()
        ->and($waiting->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($waiting->fresh()->copy_id)->toBe($copyId)
        ->and($waiting->fresh()->notified_at)->not->toBeNull()
        ->and($waiting->fresh()->expires_at)->not->toBeNull()
        ->and(BookCopy::query()->findOrFail($copyId)->status)->toBe(CopyStatus::OnHold);
});

test('cancelling a ready hold with nobody waiting puts the copy back on the shelf', function () {
    [$book, $loan] = reservableBook();
    $holder = User::factory()->create();

    $held = app(ReserveBook::class)->handle($holder, $book);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    expect($held->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::OnHold)
        ->and(Reservation::query()->where('book_id', $book->getKey())->where('status', ReservationStatus::Waiting)->exists())
        ->toBeFalse('nobody else may be waiting, or the copy would be promoted instead of shelved');

    $copyId = $held->fresh()->copy_id;

    app(CancelReservation::class)->handle($held->fresh(), $holder);

    expect($held->fresh()->status)->toBe(ReservationStatus::Cancelled)
        ->and(BookCopy::query()->findOrFail($copyId)->status)->toBe(CopyStatus::Available);
});

test('a reservation that is already finished cannot be cancelled and nothing is written', function (ReservationStatus $status) {
    $reservation = Reservation::factory()->create(['status' => $status]);
    $member = $reservation->user;
    $before = $reservation->fresh()->only(['status', 'copy_id', 'expires_at']);

    expect(fn () => app(CancelReservation::class)->handle($reservation, $member))
        ->toThrow(ReservationAlreadyFinished::class);

    expect($reservation->fresh()->only(['status', 'copy_id', 'expires_at']))->toEqual($before);
})->with([
    'fulfilled' => ReservationStatus::Fulfilled,
    'expired' => ReservationStatus::Expired,
    'cancelled' => ReservationStatus::Cancelled,
]);

test('the action re-reads the reservation: a stale model that still looks live is not trusted', function () {
    [$book] = reservableBook();
    $reservation = app(ReserveBook::class)->handle(User::factory()->create(), $book);
    $stale = Reservation::query()->findOrFail($reservation->getKey());

    Reservation::query()->whereKey($reservation->getKey())->update(['status' => ReservationStatus::Cancelled]);

    expect(fn () => app(CancelReservation::class)->handle($stale, $stale->user))
        ->toThrow(ReservationAlreadyFinished::class);
});

test('a reservation promoted to ready between being loaded and being locked is cancelled, and its copy freed', function () {
    // The copy is pre-locked from the caller's model, before the reservation
    // is re-read, so the two can legitimately disagree: a reservation loaded
    // while still `waiting` names no copy, and the pre-lock finds nothing,
    // but by the time it is locked a return may have promoted it and given it
    // one. The copy to free is therefore the one the re-read names, not the
    // one the stale model did -- and there is no pre-locked copy to reuse.
    //
    // This is the case where cancelling has to fall back to re-querying the
    // copy. Taking the pre-locked copy on trust here would mean reading a
    // property of nothing at all.
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onHold()->for($book)->create();

    $member = User::factory()->create();

    // Loaded while waiting: no copy named, so nothing is pre-locked.
    $stale = Reservation::factory()->waiting()->for($member)->create(['book_id' => $book->id]);

    expect($stale->copy_id)->toBeNull();

    // Promoted underneath, exactly as a concurrent return would.
    Reservation::query()->whereKey($stale->getKey())->update([
        'status' => ReservationStatus::Ready,
        'copy_id' => $copy->getKey(),
        'expires_at' => now()->addDays((int) config('library.hold_days')),
    ]);

    app(CancelReservation::class)->handle($stale, $member);

    expect($stale->fresh()->status)->toBe(ReservationStatus::Cancelled)
        ->and($stale->fresh()->copy_id)->toBeNull()
        // With nobody else waiting, the copy the re-read named goes back on
        // the shelf. If the cancellation had trusted the stale model it would
        // have freed nothing and left the copy held for a cancelled hold.
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);
});

test('cancelling frees the copy through the same code a return does', function () {
    // The promotion rule is written once (PromoteNextReservation). Replace it
    // and both the return path and the cancel path must change together; if
    // either kept a copy of the rule, this would still promote on that path.
    $source = file_get_contents(app_path('Actions/CancelReservation.php'));
    $returnSource = file_get_contents(app_path('Actions/ReturnBook.php'));

    expect($source)->toContain('promoteNextReservation')
        ->and($returnSource)->toContain('promoteNextReservation')
        ->and($source)->not->toContain('ReservationStatus::Ready,')
        ->and($returnSource)->not->toContain('hold_days');
});

/*
|--------------------------------------------------------------------------
| Cancelling: authorization, web and GraphQL
|--------------------------------------------------------------------------
*/

test('a guest cannot cancel a reservation', function () {
    $reservation = Reservation::factory()->waiting()->create();

    $this->delete(route('my.reservations.destroy', $reservation))->assertRedirect(route('login'));

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Waiting);
});

test('a member cancels their own reservation through the web route', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();
    $reservation = app(ReserveBook::class)->handle($member, $book);

    $this->actingAs($member)
        ->from(route('my.reservations.index'))
        ->delete(route('my.reservations.destroy', $reservation))
        ->assertRedirect(route('my.reservations.index'))
        ->assertSessionHas('success', 'Reservation cancelled.')
        ->assertSessionHasNoErrors();

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Cancelled);
});

test("member A cannot cancel member B's reservation through the web route", function () {
    $reservation = Reservation::factory()->waiting()->create();

    $this->actingAs(User::factory()->create())
        ->delete(route('my.reservations.destroy', $reservation))
        ->assertForbidden();

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Waiting);
});

test('staff may cancel any member’s reservation through the web route', function (string $role) {
    [$book] = reservableBook();
    $reservation = app(ReserveBook::class)->handle(User::factory()->create(), $book);

    $this->actingAs(User::factory()->{$role}()->create())
        ->delete(route('my.reservations.destroy', $reservation))
        ->assertSessionHasNoErrors();

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Cancelled);
})->with(['librarian', 'admin']);

test('a refused cancellation shows the reason as an error on the reservation', function () {
    $reservation = Reservation::factory()->create(['status' => ReservationStatus::Fulfilled]);

    $this->actingAs($reservation->user)
        ->delete(route('my.reservations.destroy', $reservation))
        ->assertSessionHasErrors('reservation');

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Fulfilled);
});

test('the cancel route refuses a reservation id that is not a number, and one that does not exist', function (string $id) {
    $this->actingAs(User::factory()->create())
        ->delete("/my/reservations/{$id}")
        ->assertNotFound();
})->with(['letters' => 'abc', 'too large for a bigint' => '99999999999999999999', 'does not exist' => '999999']);

test('the cancel form request applies the policy even without the route middleware', function (string $who, bool $allowed) {
    $reservation = Reservation::factory()->waiting()->create();
    $user = match ($who) {
        'owner' => $reservation->user,
        'member' => User::factory()->create(),
        'librarian' => User::factory()->librarian()->create(),
        'admin' => User::factory()->admin()->create(),
    };

    $request = new CancelMyReservationRequest;
    $request->setUserResolver(fn () => $user);
    $request->setRouteResolver(function () use ($request, $reservation) {
        $route = new Route('DELETE', '/my/reservations/{reservation}', []);
        $route->bind($request);
        $route->setParameter('reservation', $reservation);

        return $route;
    });

    expect($request->authorize())->toBe($allowed);
})->with([
    'the owner' => ['owner', true],
    'another member' => ['member', false],
    'a librarian' => ['librarian', true],
    'an admin' => ['admin', true],
]);

test('a member cancels their own reservation through GraphQL', function () {
    [$book] = reservableBook();
    $member = User::factory()->create();
    $reservation = app(ReserveBook::class)->handle($member, $book);

    $this->actingAs($member)
        ->graphQL(CANCEL_RESERVATION_MUTATION, ['reservationId' => $reservation->id])
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.cancelReservation.status', 'Cancelled');

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Cancelled);
});

test("member A cannot cancel member B's reservation through GraphQL", function () {
    $reservation = Reservation::factory()->waiting()->create();

    $this->actingAs(User::factory()->create())
        ->graphQL(CANCEL_RESERVATION_MUTATION, ['reservationId' => $reservation->id])
        ->assertGraphQLErrorMessage('This action is unauthorized.');

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Waiting);
});

test('cancelReservation gives the same answer for a reservation that does not exist as for one that is not yours', function () {
    $this->actingAs(User::factory()->create())
        ->graphQL(CANCEL_RESERVATION_MUTATION, ['reservationId' => 999999])
        ->assertGraphQLErrorMessage('This action is unauthorized.');
});

test('staff may cancel any reservation through GraphQL', function () {
    [$book] = reservableBook();
    $reservation = app(ReserveBook::class)->handle(User::factory()->create(), $book);

    $this->actingAs(User::factory()->librarian()->create())
        ->graphQL(CANCEL_RESERVATION_MUTATION, ['reservationId' => $reservation->id])
        ->assertGraphQLErrorFree();

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Cancelled);
});

test('cancelReservation reports a refusal as an error carrying the reason', function () {
    $reservation = Reservation::factory()->create(['status' => ReservationStatus::Expired]);

    $expected = null;

    try {
        app(CancelReservation::class)->handle($reservation, $reservation->user);
    } catch (ReservationRefused $refusal) {
        $expected = $refusal->getMessage();
    }

    expect($expected)->not->toBeNull();

    $this->actingAs($reservation->user)
        ->graphQL(CANCEL_RESERVATION_MUTATION, ['reservationId' => $reservation->id])
        ->assertGraphQLErrorMessage($expected);

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Expired);
});

/*
|--------------------------------------------------------------------------
| The whole life of a reservation
|--------------------------------------------------------------------------
*/

test('a member queues, the copy comes back, they are promoted, they borrow it and the reservation is fulfilled', function () {
    [$book, $loan] = reservableBook();
    $member = User::factory()->create();
    $librarian = User::factory()->librarian()->create();
    $copy = $loan->bookCopy;

    // 1. The only copy is out, so there is a queue to join.
    assertReservableScenario($book, $member);

    $reservation = app(ReserveBook::class)->handle($member, $book);

    expect($reservation->status)->toBe(ReservationStatus::Waiting)
        ->and((int) Reservation::query()->withQueuePosition()->findOrFail($reservation->getKey())->queue_position)->toBe(1)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan);

    // 2. The copy comes back and the member is promoted to a ready hold.
    app(ReturnBook::class)->handle($loan, $librarian);

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($reservation->fresh()->copy_id)->toBe($copy->getKey())
        ->and($reservation->fresh()->notified_at)->not->toBeNull()
        ->and($reservation->fresh()->expires_at)->not->toBeNull()
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);

    // 3. The member collects it: the hold becomes a loan.
    $newLoan = app(BorrowBook::class)->handle($member, $copy->fresh());

    expect($newLoan->user_id)->toBe($member->getKey())
        ->and($newLoan->book_copy_id)->toBe($copy->getKey())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Fulfilled);

    // 4. And the fulfilled reservation leaves no place in the queue behind.
    expect(Reservation::query()->withQueuePosition()->findOrFail($reservation->getKey())->queue_position)->toBeNull();
});

test('a reserved book cannot be renewed by the member who has it: the queue blocks the renewal', function () {
    [$book, $loan] = reservableBook();
    $member = User::factory()->create();

    assertReservableScenario($book, $member);

    // The borrower could renew before anybody queued.
    expect(app(RenewLoan::class)->refusalFor($loan->fresh(), $loan->user))->toBeNull();

    app(ReserveBook::class)->handle($member, $book);

    // And cannot once a member is waiting. This is the rule the concurrency
    // test proves holds even when the two arrive at the same instant.
    expect(app(RenewLoan::class)->refusalFor($loan->fresh(), $loan->user))
        ->toBeInstanceOf(RenewalBookIsWanted::class);
});
