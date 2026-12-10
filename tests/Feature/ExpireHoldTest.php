<?php

use App\Actions\BorrowBook;
use App\Actions\ExpireHold;
use App\Actions\PromoteNextReservation;
use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\CopyOnHoldForAnother;
use App\Exceptions\HoldNotExpirable;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * One copy, held at the desk for one member, whose hold ran out $daysAgo
 * library days ago.
 *
 * The expiry date is built from the library clock rather than from UTC,
 * because that is the calendar the rule is written against: a hold stored at
 * 06:00 UTC is still live all through the Manila day it falls on. Setting it
 * at midday on the library clock keeps every test clear of both midnights, so
 * a test that means "yesterday" cannot accidentally sit on a boundary.
 */
function holdThatRanOut(int $daysAgo, ?Book $book = null, ?User $member = null): Reservation
{
    $copy = BookCopy::factory()->onHold()->create(array_filter(['book_id' => $book?->id]));

    return Reservation::factory()
        ->for($member ?? User::factory()->create())
        ->holding($copy)
        ->create(['expires_at' => libraryMidday($daysAgo)]);
}

/**
 * Midday on the library clock, $daysAgo days before today, as a UTC moment.
 */
function libraryMidday(int $daysAgo): CarbonImmutable
{
    return CarbonImmutable::now(config('library.timezone'))
        ->subDays($daysAgo)
        ->setTime(12, 0)
        ->utc();
}

/**
 * Put a member in the queue behind a hold, for the same book.
 */
function waitingBehind(Reservation $hold): Reservation
{
    return Reservation::factory()
        ->for(User::factory()->create())
        ->for(Book::query()->findOrFail($hold->book_id))
        ->waiting()
        ->create();
}

test('a ready hold past its expiry becomes expired and the copy is released', function () {
    $hold = holdThatRanOut(1);
    $copy = $hold->copy;

    // The scenario is real: a live hold on a copy nobody else can take.
    expect($hold->status)->toBe(ReservationStatus::Ready)
        ->and($hold->copy_id)->toBe($copy->getKey())
        ->and($copy->status)->toBe(CopyStatus::OnHold);

    app(ExpireHold::class)->handle($hold);

    expect($hold->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($hold->fresh()->copy_id)->toBeNull()
        ->and($hold->fresh()->expires_at)->toBeNull()
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);
});

test('the next member in line is promoted and the copy stays on hold for them', function () {
    $this->freezeSecond();

    $hold = holdThatRanOut(1);
    $copy = $hold->copy;
    $next = waitingBehind($hold);

    expect($next->status)->toBe(ReservationStatus::Waiting)
        ->and($next->copy_id)->toBeNull()
        ->and($next->book_id)->toBe($hold->book_id);

    $promoted = app(ExpireHold::class)->handle($hold);

    expect($promoted->is($next))->toBeTrue()
        ->and($next->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($next->fresh()->copy_id)->toBe($copy->getKey())
        ->and($next->fresh()->notified_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($next->fresh()->expires_at->toDateTimeString())
        ->toBe(now()->addDays((int) config('library.hold_days'))->toDateTimeString())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
});

test('with nobody waiting the copy goes back on the shelf', function () {
    $hold = holdThatRanOut(1);
    $copy = $hold->copy;

    expect(Reservation::query()->where('book_id', $hold->book_id)->where('status', ReservationStatus::Waiting)->count())
        ->toBe(0);

    $promoted = app(ExpireHold::class)->handle($hold);

    expect($promoted)->toBeNull()
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);
});

test('a hold whose last day is still running is refused and untouched', function () {
    // Today on the library clock: the member has the rest of the day to come in.
    $hold = holdThatRanOut(0);
    $copy = $hold->copy;

    expect($hold->status)->toBe(ReservationStatus::Ready);

    expect(fn () => app(ExpireHold::class)->handle($hold))
        ->toThrow(HoldNotExpirable::class);

    expect($hold->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($hold->fresh()->copy_id)->toBe($copy->getKey())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
});

test('a hold expiring tomorrow is refused', function () {
    $hold = holdThatRanOut(-1);

    expect(fn () => app(ExpireHold::class)->handle($hold))
        ->toThrow(HoldNotExpirable::class);

    expect($hold->fresh()->status)->toBe(ReservationStatus::Ready);
});

test('a hold is kept through the whole of its last library day', function () {
    // 23:30 on the library clock on the day the hold runs out. The member
    // could still walk in, so the hold must survive: this is the case an
    // exact-timestamp rule would get wrong.
    $libraryNow = CarbonImmutable::now(config('library.timezone'))->setTime(23, 30);
    $this->travelTo($libraryNow->utc());

    $hold = holdThatRanOut(0);

    expect(fn () => app(ExpireHold::class)->handle($hold))
        ->toThrow(HoldNotExpirable::class);

    expect($hold->fresh()->status)->toBe(ReservationStatus::Ready);

    // Half an hour later it is a new library day, and the hold has run out.
    $this->travelTo($libraryNow->addMinutes(31)->utc());

    app(ExpireHold::class)->handle($hold);

    expect($hold->fresh()->status)->toBe(ReservationStatus::Expired);
});

test('a hold expiring exactly at the start of today is kept for the whole day', function () {
    // PromoteNextReservation writes "now plus hold_days", so a copy promoted
    // at midnight on the library clock lands exactly on a day boundary. That
    // instant is the first moment of today, so the hold is a hold for today
    // and the member has the whole day to collect it. Expiring it would take
    // a full day off a hold for no reason other than when it was granted.
    $startOfToday = CarbonImmutable::now(config('library.timezone'))->startOfDay();

    $copy = BookCopy::factory()->onHold()->create();

    $hold = Reservation::factory()
        ->for(User::factory()->create())
        ->holding($copy)
        ->create(['expires_at' => $startOfToday->utc()]);

    expect($hold->fresh()->expires_at->setTimezone(config('library.timezone'))->toDateTimeString())
        ->toBe($startOfToday->toDateTimeString());

    expect(fn () => app(ExpireHold::class)->handle($hold))
        ->toThrow(HoldNotExpirable::class);

    // And the command does not even select it. The skip count has to be zero
    // as well as the expired count: a query that picked this row up and then
    // had the action refuse it would still expire nothing, so asserting only
    // "expired 0" would not notice the two disagreeing about the boundary.
    $this->artisan('library:expire-holds')
        ->expectsOutputToContain('Expired 0 hold(s): 0 passed to the next member, 0 skipped, 0 failed.')
        ->assertSuccessful();

    expect($hold->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
});

test('a hold expiring at the last instant of yesterday has run out', function () {
    // One second the other side of the same boundary: yesterday is over, so
    // the hold is over. This and the test above pin the boundary from both
    // sides, which is what stops it drifting by a day.
    $endOfYesterday = CarbonImmutable::now(config('library.timezone'))->startOfDay()->subSecond();

    $copy = BookCopy::factory()->onHold()->create();

    $hold = Reservation::factory()
        ->for(User::factory()->create())
        ->holding($copy)
        ->create(['expires_at' => $endOfYesterday->utc()]);

    $this->artisan('library:expire-holds')
        ->expectsOutputToContain('Expired 1 hold(s)')
        ->assertSuccessful();

    expect($hold->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);
});

test('a reservation that is not ready is refused and its copy untouched', function (string $status) {
    $copy = BookCopy::factory()->onHold()->create();

    $reservation = Reservation::factory()
        ->for(User::factory()->create())
        ->holding($copy)
        ->create([
            'status' => $status,
            'expires_at' => libraryMidday(1),
        ]);

    expect($reservation->fresh()->status->value)->toBe($status);

    expect(fn () => app(ExpireHold::class)->handle($reservation))
        ->toThrow(HoldNotExpirable::class);

    expect($reservation->fresh()->status->value)->toBe($status)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
})->with(['waiting', 'fulfilled', 'cancelled', 'expired']);

test('a waiting reservation holding no copy is refused', function () {
    $reservation = Reservation::factory()
        ->for(User::factory()->create())
        ->waiting()
        ->create();

    expect($reservation->copy_id)->toBeNull();

    expect(fn () => app(ExpireHold::class)->handle($reservation))
        ->toThrow(HoldNotExpirable::class);

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Waiting);
});

test('the member who lost the hold can no longer borrow that copy', function () {
    $hold = holdThatRanOut(1);
    $copy = $hold->copy;
    $loser = $hold->user;
    $next = waitingBehind($hold);

    app(ExpireHold::class)->handle($hold);

    // The copy is now held for somebody else, so the member who let the hold
    // lapse is refused at the desk exactly as any other member would be.
    expect(fn () => app(BorrowBook::class)->handle($loser, $copy->fresh()))
        ->toThrow(CopyOnHoldForAnother::class);

    expect($copy->fresh()->status)->toBe(CopyStatus::OnHold)
        ->and($next->fresh()->copy_id)->toBe($copy->getKey());
});

test('the promoted member can borrow the copy', function () {
    $hold = holdThatRanOut(1);
    $copy = $hold->copy;
    $next = waitingBehind($hold);

    app(ExpireHold::class)->handle($hold);

    $loan = app(BorrowBook::class)->handle($next->user, $copy->fresh());

    expect($loan->book_copy_id)->toBe($copy->getKey())
        ->and($loan->user_id)->toBe($next->user_id)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and($next->fresh()->status)->toBe(ReservationStatus::Fulfilled);
});

test('the command expires a lapsed hold and reports what it did', function () {
    $hold = holdThatRanOut(1);
    $copy = $hold->copy;
    $next = waitingBehind($hold);

    $this->artisan('library:expire-holds')
        ->expectsOutputToContain('Expired 1 hold(s): 1 passed to the next member, 0 skipped, 0 failed.')
        ->assertSuccessful();

    expect($hold->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($next->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
});

test('the command leaves a hold that has not run out alone', function () {
    $live = holdThatRanOut(0);

    $this->artisan('library:expire-holds')
        ->expectsOutputToContain('Expired 0 hold(s)')
        ->assertSuccessful();

    expect($live->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($live->copy->fresh()->status)->toBe(CopyStatus::OnHold);
});

test('running the command twice changes nothing the second time', function () {
    $hold = holdThatRanOut(1);
    $copy = $hold->copy;
    $next = waitingBehind($hold);

    $this->artisan('library:expire-holds')->assertSuccessful();

    $afterFirstRun = [
        'hold' => $hold->fresh()->only(['status', 'copy_id', 'expires_at']),
        'next' => $next->fresh()->only(['status', 'copy_id', 'notified_at', 'expires_at']),
        'copy' => $copy->fresh()->status,
    ];

    // The first run must actually have done the work, or "unchanged" is empty.
    expect($afterFirstRun['hold']['status'])->toBe(ReservationStatus::Expired)
        ->and($afterFirstRun['next']['status'])->toBe(ReservationStatus::Ready);

    // The promoted hold is itself live and well inside its own hold period, so
    // the second run has nothing it is allowed to touch.
    $this->artisan('library:expire-holds')
        ->expectsOutputToContain('Expired 0 hold(s)')
        ->assertSuccessful();

    expect($hold->fresh()->only(['status', 'copy_id', 'expires_at']))->toEqual($afterFirstRun['hold'])
        ->and($next->fresh()->only(['status', 'copy_id', 'notified_at', 'expires_at']))->toEqual($afterFirstRun['next'])
        ->and($copy->fresh()->status)->toBe($afterFirstRun['copy']);
});

test('a hold already expired by an earlier run is skipped, not released again', function () {
    $hold = holdThatRanOut(1);
    $copy = $hold->copy;

    app(ExpireHold::class)->handle($hold);

    expect($hold->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);

    // Somebody borrows the shelved copy before the next run.
    $borrower = User::factory()->create();
    app(BorrowBook::class)->handle($borrower, $copy->fresh());

    expect($copy->fresh()->status)->toBe(CopyStatus::OnLoan);

    // Driving the expired reservation again must not take that copy back.
    expect(fn () => app(ExpireHold::class)->handle($hold->fresh()))
        ->toThrow(HoldNotExpirable::class);

    expect($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
});

test('a hold collected between the select and the expiry is skipped, not failed', function () {
    Log::spy();

    $lapsed = holdThatRanOut(1);
    $collected = holdThatRanOut(1);
    $collectedCopy = $collected->copy;

    // The member walks up to the desk while the command is running: the row
    // was selected as lapsed, but by the time the action re-reads it under the
    // lock the loan has been made and the reservation is `fulfilled`. This is
    // the race the status check inside ExpireHold exists for, and it is the
    // same shape as the second of two runs finding a hold already expired.
    $this->mock(PromoteNextReservation::class, function ($mock) use ($collected, $collectedCopy) {
        $real = new PromoteNextReservation;
        $collectedAlready = false;

        $mock->shouldReceive('handle')
            ->andReturnUsing(function (BookCopy $copy, $at) use (&$collectedAlready, $collected, $collectedCopy, $real) {
                // The first hold is released normally, and that is the moment
                // the member for the second one reaches the desk.
                if (! $collectedAlready) {
                    $collectedAlready = true;
                    app(BorrowBook::class)->handle($collected->user, $collectedCopy->fresh());
                }

                return $real->handle($copy, $at);
            });
    });

    $this->artisan('library:expire-holds')
        ->expectsOutputToContain('Expired 1 hold(s): 0 passed to the next member, 1 skipped, 0 failed.')
        ->assertSuccessful();

    // The collected hold was left exactly as the desk left it...
    expect($collected->fresh()->status)->toBe(ReservationStatus::Fulfilled)
        ->and($collectedCopy->fresh()->status)->toBe(CopyStatus::OnLoan)
        // ...the genuinely lapsed one was still expired...
        ->and($lapsed->fresh()->status)->toBe(ReservationStatus::Expired);

    // ...and a skip was never logged as a failure.
    Log::shouldNotHaveReceived('error');
});

test('one reservation failing does not stop the others being processed', function () {
    Log::spy();

    $first = holdThatRanOut(3);
    $broken = holdThatRanOut(2);
    $last = holdThatRanOut(1);

    expect(Reservation::query()->whereKey($broken->getKey())->value('status'))
        ->toBe(ReservationStatus::Ready);

    // The middle one is made to fail inside the action, where a real failure
    // would happen: releasing its copy raises. Everything else goes through
    // the genuine PromoteNextReservation, so the two healthy holds either side
    // are expired by the real code rather than by a double.
    $brokenCopyId = $broken->copy_id;

    $this->mock(PromoteNextReservation::class, function ($mock) use ($brokenCopyId) {
        $real = new PromoteNextReservation;

        $mock->shouldReceive('handle')
            ->andReturnUsing(function (BookCopy $copy, $at) use ($brokenCopyId, $real) {
                if ($copy->getKey() === $brokenCopyId) {
                    throw new RuntimeException('the shelf caught fire');
                }

                return $real->handle($copy, $at);
            });
    });

    $this->artisan('library:expire-holds')
        ->expectsOutputToContain('Expired 2 hold(s): 0 passed to the next member, 0 skipped, 1 failed.')
        ->assertFailed();

    // The two healthy holds either side of the broken one were both done.
    expect($first->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($last->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($first->copy->fresh()->status)->toBe(CopyStatus::Available)
        ->and($last->copy->fresh()->status)->toBe(CopyStatus::Available);

    // The one that failed was rolled back whole: it is still a live hold on
    // its copy, not half-expired with the copy orphaned.
    expect($broken->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($broken->fresh()->copy_id)->toBe($brokenCopyId)
        ->and(BookCopy::query()->whereKey($brokenCopyId)->value('status'))
        ->toBe(CopyStatus::OnHold);

    // And the failure was recorded rather than swallowed.
    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $message === 'Could not expire a hold.'
            && $context['reservation_id'] === $broken->getKey());
});

test('the command logs a summary of what it did', function () {
    Log::spy();

    $hold = holdThatRanOut(1);
    waitingBehind($hold);

    $this->artisan('library:expire-holds')->assertSuccessful();

    Log::shouldHaveReceived('info')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $message === 'Expired uncollected holds.'
            && $context === ['expired' => 1, 'promoted' => 1, 'skipped' => 0, 'failed' => 0]);
});

test('three queued members, the first two let their holds lapse, the third ends up holding the copy', function () {
    $book = Book::factory()->create();

    $first = holdThatRanOut(1, $book);
    $copy = $first->copy;
    $second = waitingBehind($first);
    $third = waitingBehind($first);

    // One copy, three members, in the order they queued.
    expect(BookCopy::query()->where('book_id', $book->getKey())->count())->toBe(1)
        ->and($first->status)->toBe(ReservationStatus::Ready)
        ->and($second->status)->toBe(ReservationStatus::Waiting)
        ->and($third->status)->toBe(ReservationStatus::Waiting)
        ->and($second->getKey())->toBeLessThan($third->getKey());

    // Night one: the first member never came in.
    $this->artisan('library:expire-holds')->assertSuccessful();

    expect($first->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($second->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($second->fresh()->copy_id)->toBe($copy->getKey())
        ->and($third->fresh()->status)->toBe(ReservationStatus::Waiting)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);

    // The second member's hold now runs out too.
    $this->travelTo(now()->addDays((int) config('library.hold_days') + 1));

    $this->artisan('library:expire-holds')->assertSuccessful();

    expect($second->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($third->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($third->fresh()->copy_id)->toBe($copy->getKey())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);

    // The third member comes in and gets the book.
    $loan = app(BorrowBook::class)->handle($third->user, $copy->fresh());

    expect($loan->user_id)->toBe($third->user_id)
        ->and($third->fresh()->status)->toBe(ReservationStatus::Fulfilled)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
});

test('a member who loses a hold does not go back into the queue', function () {
    $hold = holdThatRanOut(1);
    $loser = $hold->user;

    app(ExpireHold::class)->handle($hold);

    // The expired reservation is finished history, not a place in a queue:
    // nothing of this member's is left waiting for the book.
    expect(Reservation::query()
        ->where('user_id', $loser->getKey())
        ->whereIn('status', [ReservationStatus::Waiting, ReservationStatus::Ready])
        ->count())->toBe(0)
        ->and($hold->fresh()->status)->toBe(ReservationStatus::Expired);
});

test('a hold promoted between being loaded and being locked expires on the copy the re-read names', function () {
    // The copy is pre-locked from the caller's model, before the reservation
    // is re-read, so the two can disagree: a reservation loaded while still
    // `waiting` names no copy and nothing is pre-locked, but by the time it
    // is locked a return may have promoted it and started its hold.
    //
    // The copy to hand on is the one the re-read names. There is no pre-locked
    // copy to reuse here, so this is the path that must fall back to querying
    // for it; taking the pre-locked copy on trust would read a property of
    // nothing at all.
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onHold()->for($book)->create();

    // Loaded while waiting: no copy named.
    $stale = Reservation::factory()->waiting()->create(['book_id' => $book->id]);

    expect($stale->copy_id)->toBeNull();

    // Promoted underneath, with a hold that has already run out.
    Reservation::query()->whereKey($stale->getKey())->update([
        'status' => ReservationStatus::Ready,
        'copy_id' => $copy->getKey(),
        'expires_at' => libraryMidday(1),
    ]);

    $promoted = app(ExpireHold::class)->handle($stale);

    expect($stale->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($stale->fresh()->copy_id)->toBeNull()
        // Nobody else is queueing, so the copy goes back on the shelf. Had the
        // action trusted the stale model it would have freed nothing.
        ->and($promoted)->toBeNull()
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);
});
