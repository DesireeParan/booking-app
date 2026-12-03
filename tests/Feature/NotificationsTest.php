<?php

use App\Actions\BorrowBook;
use App\Actions\CancelReservation;
use App\Actions\ExpireHold;
use App\Actions\ReturnBook;
use App\Enums\CopyStatus;
use App\Enums\Locale;
use App\Enums\ReservationStatus;
use App\Enums\Role;
use App\Events\BookBorrowed;
use App\Events\BookReturned;
use App\Events\HoldExpired;
use App\Events\ReservationReady;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\HoldExpiredNotification;
use App\Notifications\LoanReceiptNotification;
use App\Notifications\ReservationReadyNotification;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/**
 * Midday on the library clock, $daysAgo days before today, as a UTC moment.
 *
 * The same helper ExpireHoldTest uses, for the same reason: a hold's expiry is
 * read as a *day* on the library calendar, so a timestamp built from UTC could
 * land on the wrong side of a Manila midnight and make a test mean something
 * other than it says.
 */
function libraryMiddayFor(int $daysAgo): CarbonImmutable
{
    return CarbonImmutable::now(config('library.timezone'))
        ->subDays($daysAgo)
        ->setTime(12, 0)
        ->utc();
}

/**
 * One copy of one book, held at the desk for $member, whose hold ran out
 * $daysAgo library days ago.
 */
function lapsedHoldFor(User $member, ?Book $book = null, int $daysAgo = 1): Reservation
{
    $copy = BookCopy::factory()->onHold()->create(array_filter(['book_id' => $book?->id]));

    return Reservation::factory()
        ->for($member)
        ->holding($copy)
        ->create(['expires_at' => libraryMiddayFor($daysAgo)]);
}

/**
 * A copy of $book on the shelf, ready to be lent.
 */
function shelfCopyOf(Book $book): BookCopy
{
    return BookCopy::factory()->available()->create(['book_id' => $book->getKey()]);
}

/*
|--------------------------------------------------------------------------
| 1. Each action fires its event, once, with the right payload
|--------------------------------------------------------------------------
*/

test('borrowing fires BookBorrowed once, carrying the loan that was created', function () {
    Event::fake([BookBorrowed::class]);

    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    // The scenario is real: a shelf copy and a member who may borrow it.
    expect($copy->status)->toBe(CopyStatus::Available)
        ->and($member->loans()->whereNull('returned_at')->count())->toBe(0);

    $loan = app(BorrowBook::class)->handle($member, $copy);

    Event::assertDispatchedTimes(BookBorrowed::class, 1);
    Event::assertDispatched(
        BookBorrowed::class,
        fn (BookBorrowed $event): bool => $event->loan->is($loan)
            && $event->loan->user_id === $member->getKey()
            && $event->loan->book_copy_id === $copy->getKey()
    );
});

test('returning fires BookReturned once, carrying the loan that was closed', function () {
    Event::fake([BookReturned::class]);

    $staff = User::factory()->create(['role' => Role::Librarian]);
    $copy = BookCopy::factory()->onLoan()->create();
    $loan = Loan::factory()->active()->create(['book_copy_id' => $copy->getKey()]);

    expect($loan->returned_at)->toBeNull()
        ->and($copy->status)->toBe(CopyStatus::OnLoan);

    app(ReturnBook::class)->handle($loan, $staff);

    Event::assertDispatchedTimes(BookReturned::class, 1);
    Event::assertDispatched(
        BookReturned::class,
        fn (BookReturned $event): bool => $event->loan->is($loan)
            && $event->loan->returned_at !== null
    );
});

test('an expiry fires HoldExpired once, carrying the reservation that lapsed', function () {
    Event::fake([HoldExpired::class]);

    $member = User::factory()->create();
    $hold = lapsedHoldFor($member);

    expect($hold->status)->toBe(ReservationStatus::Ready)
        ->and($hold->copy_id)->not->toBeNull();

    app(ExpireHold::class)->handle($hold);

    Event::assertDispatchedTimes(HoldExpired::class, 1);
    Event::assertDispatched(
        HoldExpired::class,
        fn (HoldExpired $event): bool => $event->reservation->is($hold)
            && $event->reservation->user_id === $member->getKey()
            && $event->reservation->status === ReservationStatus::Expired
    );
});

/*
|--------------------------------------------------------------------------
| 2. ReservationReady fires from all three promotion paths
|--------------------------------------------------------------------------
|
| The point of extracting PromoteNextReservation was that a return, a
| cancellation and an expiry must do the same thing with a freed copy. Firing
| the event from that one action is what makes "the next member is told"
| true on all three paths rather than on whichever one was written first.
*/

test('ReservationReady fires when a return promotes the next member', function () {
    Event::fake([ReservationReady::class]);

    $staff = User::factory()->create(['role' => Role::Librarian]);
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onLoan()->create(['book_id' => $book->getKey()]);
    $loan = Loan::factory()->active()->create(['book_copy_id' => $copy->getKey()]);

    $nextInLine = User::factory()->create();
    $waiting = Reservation::factory()->for($nextInLine)->for($book)->waiting()->create();

    expect($waiting->status)->toBe(ReservationStatus::Waiting);

    app(ReturnBook::class)->handle($loan, $staff);

    Event::assertDispatchedTimes(ReservationReady::class, 1);
    Event::assertDispatched(
        ReservationReady::class,
        fn (ReservationReady $event): bool => $event->reservation->is($waiting)
            && $event->reservation->user_id === $nextInLine->getKey()
    );
});

test('ReservationReady fires when a cancellation promotes the next member', function () {
    Event::fake([ReservationReady::class]);

    $holder = User::factory()->create();
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onHold()->create(['book_id' => $book->getKey()]);
    $hold = Reservation::factory()->for($holder)->holding($copy)->create();

    $nextInLine = User::factory()->create();
    $waiting = Reservation::factory()->for($nextInLine)->for($book)->waiting()->create();

    expect($hold->status)->toBe(ReservationStatus::Ready)
        ->and($copy->status)->toBe(CopyStatus::OnHold);

    app(CancelReservation::class)->handle($hold, $holder);

    Event::assertDispatchedTimes(ReservationReady::class, 1);
    Event::assertDispatched(
        ReservationReady::class,
        fn (ReservationReady $event): bool => $event->reservation->is($waiting)
    );
});

test('ReservationReady fires when an expiry promotes the next member', function () {
    Event::fake([ReservationReady::class]);

    $book = Book::factory()->create();
    $hold = lapsedHoldFor(User::factory()->create(), $book);

    $nextInLine = User::factory()->create();
    $waiting = Reservation::factory()->for($nextInLine)->for($book)->waiting()->create();

    app(ExpireHold::class)->handle($hold);

    Event::assertDispatchedTimes(ReservationReady::class, 1);
    Event::assertDispatched(
        ReservationReady::class,
        fn (ReservationReady $event): bool => $event->reservation->is($waiting)
            && $event->reservation->user_id === $nextInLine->getKey()
    );
});

test('nobody is promoted and no ReservationReady fires when the queue is empty', function () {
    Event::fake([ReservationReady::class]);

    $hold = lapsedHoldFor(User::factory()->create());
    $copy = $hold->copy;

    expect(Reservation::query()->where('book_id', $hold->book_id)
        ->where('status', ReservationStatus::Waiting)->count())->toBe(0);

    app(ExpireHold::class)->handle($hold);

    expect($copy->fresh()->status)->toBe(CopyStatus::Available);
    Event::assertNotDispatched(ReservationReady::class);
});

/*
|--------------------------------------------------------------------------
| 3. No event escapes a transaction that rolled back
|--------------------------------------------------------------------------
|
| Event::fake() cannot answer this. The fake dispatcher records a dispatch the
| moment it is made, so a faked event looks "dispatched" even when the
| transaction around it is thrown away: the whole mechanism being tested
| (ShouldDispatchAfterCommit, which lives in the real dispatcher) is the thing
| the fake replaces. These tests therefore use the real dispatcher and count
| with a listener of their own.
*/

test('BookBorrowed does not reach a listener when the surrounding transaction rolls back', function () {
    $heard = 0;
    Event::listen(BookBorrowed::class, function () use (&$heard): void {
        $heard++;
    });

    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    try {
        DB::transaction(function () use ($member, $copy, &$heard): void {
            app(BorrowBook::class)->handle($member, $copy);

            // The loan really was written inside this transaction: the thing
            // being rolled back is a real borrow, not an empty one.
            expect(Loan::query()->where('book_copy_id', $copy->getKey())->exists())->toBeTrue()
                ->and($heard)->toBe(0);

            throw new RuntimeException('something later went wrong');
        });
    } catch (RuntimeException) {
        // Expected: this is what rolls the borrow back.
    }

    expect(Loan::query()->where('book_copy_id', $copy->getKey())->exists())->toBeFalse()
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available)
        ->and($heard)->toBe(0);
});

test('ReservationReady does not reach a listener when the promotion rolls back', function () {
    $heard = 0;
    Event::listen(ReservationReady::class, function () use (&$heard): void {
        $heard++;
    });

    $staff = User::factory()->create(['role' => Role::Librarian]);
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onLoan()->create(['book_id' => $book->getKey()]);
    $loan = Loan::factory()->active()->create(['book_copy_id' => $copy->getKey()]);
    $waiting = Reservation::factory()->for(User::factory())->for($book)->waiting()->create();

    try {
        DB::transaction(function () use ($loan, $staff, $waiting): void {
            app(ReturnBook::class)->handle($loan, $staff);

            // The promotion really happened inside the transaction.
            expect($waiting->fresh()->status)->toBe(ReservationStatus::Ready);

            throw new RuntimeException('something later went wrong');
        });
    } catch (RuntimeException) {
        // Expected.
    }

    expect($waiting->fresh()->status)->toBe(ReservationStatus::Waiting)
        ->and($loan->fresh()->returned_at)->toBeNull()
        ->and($heard)->toBe(0);
});

test('a committed borrow does reach the listener, so the rollback test is not vacuous', function () {
    $heard = 0;
    Event::listen(BookBorrowed::class, function () use (&$heard): void {
        $heard++;
    });

    $copy = BookCopy::factory()->available()->create();

    DB::transaction(function () use ($copy, &$heard): void {
        app(BorrowBook::class)->handle(User::factory()->create(), $copy);

        // Still held while the transaction is open...
        expect($heard)->toBe(0);
    });

    // ...and released by the commit.
    expect($heard)->toBe(1);
});

/*
|--------------------------------------------------------------------------
| 4. The notification is queued, not sent inline
|--------------------------------------------------------------------------
*/

test('the ready-to-collect notification is queued rather than sent synchronously', function () {
    Queue::fake();

    $book = Book::factory()->create();
    $hold = lapsedHoldFor(User::factory()->create(), $book);
    Reservation::factory()->for(User::factory())->for($book)->waiting()->create();

    app(ExpireHold::class)->handle($hold);

    // Nothing was delivered in this process: the work is sitting on the queue.
    Queue::assertPushed(
        SendQueuedNotifications::class,
        fn ($job): bool => $job->notification instanceof ReservationReadyNotification
    );
});

test('the notification classes declare themselves queueable with a retry policy', function () {
    foreach ([
        new ReservationReadyNotification(new Reservation),
        new HoldExpiredNotification(new Reservation),
        new LoanReceiptNotification(new Loan),
    ] as $notification) {
        expect($notification)->toBeInstanceOf(ShouldQueue::class)
            ->and($notification->tries)->toBe(3)
            ->and($notification->backoff())->toBe([60, 300, 900]);
    }
});

/*
|--------------------------------------------------------------------------
| 5. Who is notified, and in which language
|--------------------------------------------------------------------------
*/

test('only the promoted member is notified, never the member who lost the hold', function () {
    Notification::fake();

    $book = Book::factory()->create();
    $lapsing = User::factory()->create();
    $nextInLine = User::factory()->create();

    $hold = lapsedHoldFor($lapsing, $book);
    Reservation::factory()->for($nextInLine)->for($book)->waiting()->create();

    app(ExpireHold::class)->handle($hold);

    // The one who waited gets the book...
    Notification::assertSentTo($nextInLine, ReservationReadyNotification::class);
    // ...and is not told that somebody else's hold lapsed.
    Notification::assertNotSentTo($nextInLine, HoldExpiredNotification::class);

    // The one who did not come in is told their hold went, and is not told a
    // copy is waiting for them, because it is not.
    Notification::assertSentTo($lapsing, HoldExpiredNotification::class);
    Notification::assertNotSentTo($lapsing, ReservationReadyNotification::class);
});

test('a member whose locale is fil gets the Filipino mail body', function () {
    $member = User::factory()->create(['locale' => Locale::Fil]);
    $book = Book::factory()->create(['title' => 'Noli Me Tangere']);
    $copy = BookCopy::factory()->onHold()->create(['book_id' => $book->getKey()]);
    $reservation = Reservation::factory()->for($member)->holding($copy)->create([
        'expires_at' => libraryMiddayFor(-3),
    ]);

    expect($member->preferredLocale())->toBe('fil');

    $rendered = renderFor($member, new ReservationReadyNotification($reservation->fresh()));

    expect($rendered)->toContain('Nakalaan na para sa iyo ang')
        ->and($rendered)->toContain('Noli Me Tangere')
        ->and($rendered)->toContain('Tingnan ang iyong mga reserbasyon')
        // The English of the same strings is not in there as well.
        ->and($rendered)->not->toContain('is now being kept for you at the library desk')
        ->and($rendered)->not->toContain('See your reservations');
});

test('a member whose locale is en gets the English mail body', function () {
    $member = User::factory()->create(['locale' => Locale::En]);
    $book = Book::factory()->create(['title' => 'Noli Me Tangere']);
    $copy = BookCopy::factory()->onHold()->create(['book_id' => $book->getKey()]);
    $reservation = Reservation::factory()->for($member)->holding($copy)->create([
        'expires_at' => libraryMiddayFor(-3),
    ]);

    expect($member->preferredLocale())->toBe('en');

    $rendered = renderFor($member, new ReservationReadyNotification($reservation->fresh()));

    expect($rendered)->toContain('is now being kept for you at the library desk')
        ->and($rendered)->toContain('Noli Me Tangere')
        ->and($rendered)->toContain('See your reservations')
        ->and($rendered)->not->toContain('Nakalaan na para sa iyo ang');
});

test('the expiry notice is in the language of the member who lost the hold', function () {
    $member = User::factory()->create(['locale' => Locale::Fil]);
    $book = Book::factory()->create(['title' => 'Florante at Laura']);
    $reservation = Reservation::factory()->for($member)->for($book)->create([
        'status' => ReservationStatus::Expired,
    ]);

    $rendered = renderFor($member, new HoldExpiredNotification($reservation->fresh()));

    expect($rendered)->toContain('Hindi nakuha sa takdang panahon ang kopya ng')
        ->and($rendered)->toContain('Florante at Laura')
        ->and($rendered)->toContain('Ireserba itong muli')
        ->and($rendered)->not->toContain('was not collected in time');
});

test('the loan receipt carries the due date read on the library clock', function () {
    $member = User::factory()->create(['locale' => Locale::En]);
    $book = Book::factory()->create(['title' => 'Dekada 70']);
    $copy = BookCopy::factory()->available()->create(['book_id' => $book->getKey()]);

    $loan = app(BorrowBook::class)->handle($member, $copy);

    $rendered = renderFor($member, new LoanReceiptNotification($loan->fresh()));

    $expectedDate = $loan->due_at->setTimezone(config('library.timezone'))->isoFormat('LL');

    expect($rendered)->toContain('Dekada 70')
        ->and($rendered)->toContain($copy->barcode)
        ->and($rendered)->toContain($expectedDate);
});

/*
|--------------------------------------------------------------------------
| 6. A failing notification does not undo the business action
|--------------------------------------------------------------------------
*/

test('a notification that throws leaves the promotion and the expiry intact', function () {
    // The listener is what runs inside the request; make it throw where the
    // notification would be handed to the queue. Because the notification is
    // only reached after the transaction has committed, there is no
    // transaction left for the failure to roll back — which is the claim.
    Notification::fake();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('mail is down'));

    $book = Book::factory()->create();
    $lapsing = User::factory()->create();
    $nextInLine = User::factory()->create();

    $hold = lapsedHoldFor($lapsing, $book);
    $copy = $hold->copy;
    $waiting = Reservation::factory()->for($nextInLine)->for($book)->waiting()->create();

    try {
        app(ExpireHold::class)->handle($hold);
    } catch (RuntimeException) {
        // The failure surfaces, as it should: it is not swallowed.
    }

    // Every business fact stands, even though no message got out.
    expect($hold->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($hold->fresh()->copy_id)->toBeNull()
        ->and($waiting->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($waiting->fresh()->copy_id)->toBe($copy->getKey())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
});

test('a notification that throws leaves the loan borrowed', function () {
    Notification::fake();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('mail is down'));

    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    try {
        app(BorrowBook::class)->handle($member, $copy);
    } catch (RuntimeException) {
        // Expected.
    }

    expect(Loan::query()->where('book_copy_id', $copy->getKey())->whereNull('returned_at')->exists())->toBeTrue()
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
});

/*
|--------------------------------------------------------------------------
| 7. The whole chain, end to end
|--------------------------------------------------------------------------
*/

test('queue, return, promote, notify, do not collect, expire, notify, promote again', function () {
    Notification::fake();

    $book = Book::factory()->create(['title' => 'El Filibusterismo']);
    $staff = User::factory()->create(['role' => Role::Librarian]);

    $borrower = User::factory()->create();
    $firstInLine = User::factory()->create();
    $secondInLine = User::factory()->create();

    // The one copy is out on loan, so the two members behind it can only queue.
    $copy = shelfCopyOf($book);
    $loan = app(BorrowBook::class)->handle($borrower, $copy);

    expect($copy->fresh()->status)->toBe(CopyStatus::OnLoan);

    $first = Reservation::factory()->for($firstInLine)->for($book)->waiting()->create();
    $second = Reservation::factory()->for($secondInLine)->for($book)->waiting()->create();

    expect($first->status)->toBe(ReservationStatus::Waiting)
        ->and($second->status)->toBe(ReservationStatus::Waiting);

    // The copy comes back. The member who has waited longest is promoted...
    app(ReturnBook::class)->handle($loan, $staff);

    expect($first->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($first->fresh()->copy_id)->toBe($copy->getKey())
        ->and($second->fresh()->status)->toBe(ReservationStatus::Waiting)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);

    // ...and told, which is the whole point: the hold clock has started.
    Notification::assertSentTo($firstInLine, ReservationReadyNotification::class);
    Notification::assertNothingSentTo($secondInLine);

    // They do not come in. The hold runs out.
    $first->fresh()->update(['expires_at' => libraryMiddayFor(1)]);

    app(ExpireHold::class)->handle($first->fresh());

    // The one who did not collect is told their hold lapsed...
    expect($first->fresh()->status)->toBe(ReservationStatus::Expired)
        ->and($first->fresh()->copy_id)->toBeNull();
    Notification::assertSentTo($firstInLine, HoldExpiredNotification::class);

    // ...and the next member gets the copy, and is told.
    expect($second->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($second->fresh()->copy_id)->toBe($copy->getKey())
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnHold);
    Notification::assertSentTo($secondInLine, ReservationReadyNotification::class);

    // The member who lost the hold is not re-queued and is not told a copy is
    // waiting for them a second time.
    Notification::assertSentTimes(ReservationReadyNotification::class, 2);
    Notification::assertSentTimes(HoldExpiredNotification::class, 1);
});

/**
 * Send a notification for real and give back the mail that came out: subject
 * and rendered HTML body, as the member would receive it.
 *
 * It goes through notifyNow() rather than calling toMail() and reading the
 * MailMessage, for two reasons. toMail() would translate in whatever locale
 * the test process happens to be in, which would prove nothing about the
 * member's own; and a MailMessage is a description of an email, not an email,
 * so asserting on it would not show that the Blade template renders those
 * lines. Going through the notification sender is what exercises
 * HasLocalePreference: Illuminate\Notifications\NotificationSender wraps the
 * send in withLocale($notifiable->preferredLocale()).
 *
 * The suite's mailer is the `array` transport (phpunit.xml), so the message is
 * fully built and rendered and then kept in memory instead of being sent.
 */
function renderFor(User $member, object $notification): string
{
    $transport = Mail::mailer()->getSymfonyTransport();
    $alreadySent = $transport->messages()->count();

    $member->notifyNow($notification);

    $messages = $transport->messages();

    // If the notification produced no mail at all, every "does not contain"
    // assertion below it would pass against an empty string and the test
    // would be worthless. Fail here instead.
    expect($messages->count())->toBe($alreadySent + 1);

    $email = $messages->last()->getOriginalMessage();

    return $email->getSubject().' '.$email->getHtmlBody();
}

/*
|--------------------------------------------------------------------------
| 8. The database channel, and what happens when sending fails for real
|--------------------------------------------------------------------------
*/

test('the database channel stores a row a future in-app page can render', function () {
    $member = User::factory()->create();
    $book = Book::factory()->create(['title' => 'Mga Ibong Mandaragit']);
    $copy = BookCopy::factory()->onHold()->create(['book_id' => $book->getKey()]);
    $reservation = Reservation::factory()->for($member)->holding($copy)->create([
        'expires_at' => libraryMiddayFor(-3),
    ]);

    expect($member->notifications()->count())->toBe(0);

    $member->notifyNow(new ReservationReadyNotification($reservation->fresh()));

    $stored = $member->notifications()->sole();

    expect($stored->type)->toBe(ReservationReadyNotification::class)
        ->and($stored->data['title'])->toBe('Mga Ibong Mandaragit')
        ->and($stored->data['barcode'])->toBe($copy->barcode)
        ->and($stored->data['reservation_id'])->toBe($reservation->getKey())
        ->and($stored->read_at)->toBeNull();
});

test('a notification whose sending throws is retried and then lands in failed_jobs', function () {
    // A real queue (the database driver), a real worker, and a mail transport
    // that always fails: the chain this documents has to be exercised end to
    // end, because the claim is about what an operator will find afterwards.
    config(['queue.default' => 'database', 'mail.default' => 'failing']);
    config(['mail.mailers.failing' => [
        'transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1,
    ]]);

    $member = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    $loan = app(BorrowBook::class)->handle($member, $copy);

    // The borrow is committed and nothing has been sent yet. There are two
    // jobs because Laravel queues one SendQueuedNotifications per channel:
    // the mail one will fail, the database one will not. That split is the
    // point — a mail server being down does not cost the member the record.
    expect($loan->fresh()->returned_at)->toBeNull()
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and(DB::table('jobs')->count())->toBe(2)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // The database job goes through on the first pass; the mail one fails and
    // is released with the first backoff (60s) still to wait.
    runQueueOnce();
    runQueueOnce();

    expect(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // Attempt 1 is spent, and the job is waiting out the first backoff.
    expect(DB::table('jobs')->sole()->attempts)->toBe(1);

    // Still waiting: a worker that comes round before the backoff is up finds
    // nothing to do, which is what the delay is for.
    runQueueOnce();
    expect(DB::table('jobs')->sole()->attempts)->toBe(1);

    // Attempt 2, after the first 60 seconds. Travelling past each backoff
    // rather than sleeping through it is what keeps this a test rather than a
    // 21-minute wait; the lengths themselves are asserted on backoff() above.
    $this->travel(61)->seconds();
    runQueueOnce();
    expect(DB::table('jobs')->sole()->attempts)->toBe(2)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // Attempt 3 is the last the policy allows, so this is the one that fails
    // for good. If $tries were raised, the job would still be sitting in
    // `jobs` here with a fourth attempt ahead of it.
    $this->travel(301)->seconds();
    runQueueOnce();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1);

    $failed = DB::table('failed_jobs')->sole();

    expect($failed->payload)->toContain('LoanReceiptNotification')
        ->and($failed->exception)->toBeString();

    // The database channel went through, so the member still has the record
    // even though the email did not get out.
    expect($member->notifications()->count())->toBe(1);

    // And the business fact the undelivered email was about is untouched.
    expect(Loan::query()->whereKey($loan->getKey())->whereNull('returned_at')->exists())->toBeTrue()
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
});

/**
 * Run whatever is next on the queue, once.
 *
 * No --tries override: the worker is left to honour the notification's own
 * $tries, which is the policy being tested.
 */
function runQueueOnce(): void
{
    Artisan::call('queue:work', [
        '--once' => true,
        '--quiet' => true,
    ]);
}

/*
|--------------------------------------------------------------------------
| 9. A promotion notifies its member at most once
|--------------------------------------------------------------------------
|
| The gap this closes: a redelivered or retried job could re-run the action
| that promoted a member, and the member would be emailed "your book is ready"
| a second time. `notified_at` was being written at promotion and read by
| nobody, so there was nothing for a second send to check itself against.
|
| It is now written by the listener, with a conditional UPDATE, at the moment
| the member is told. See App\Listeners\NotifyMemberOfReadyHold.
*/

test('notified_at is written when the member is told, not when the copy is set aside', function () {
    Notification::fake();

    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onLoan()->create(['book_id' => $book->getKey()]);
    $loan = Loan::factory()->active()->create(['book_copy_id' => $copy->getKey()]);
    $waiting = Reservation::factory()->for(User::factory())->for($book)->waiting()->create();

    expect($waiting->notified_at)->toBeNull();

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    // The promotion happened and the member was told, so the column is set.
    expect($waiting->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($waiting->fresh()->notified_at)->not->toBeNull()
        // And the hold clock is a separate column, set at promotion.
        ->and($waiting->fresh()->expires_at)->not->toBeNull();

    Notification::assertSentTimes(ReservationReadyNotification::class, 1);
});

test('a second ReservationReady for the same promotion notifies nobody twice', function () {
    Notification::fake();

    $member = User::factory()->create();
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onLoan()->create(['book_id' => $book->getKey()]);
    $loan = Loan::factory()->active()->create(['book_copy_id' => $copy->getKey()]);
    $waiting = Reservation::factory()->for($member)->for($book)->waiting()->create();

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    // The real promotion really did notify once. Without this the re-dispatch
    // below would be proving nothing.
    expect($waiting->fresh()->status)->toBe(ReservationStatus::Ready);
    Notification::assertSentTimes(ReservationReadyNotification::class, 1);

    $claimedAt = $waiting->fresh()->notified_at;

    // This is the redelivered job: the same event, for the same reservation,
    // dispatched again. Nothing downstream can tell it from the first.
    ReservationReady::dispatch($waiting->fresh());
    ReservationReady::dispatch($waiting->fresh());

    Notification::assertSentTimes(ReservationReadyNotification::class, 1);

    // The claim is not rewritten either: it records when the member was
    // actually told.
    expect($waiting->fresh()->notified_at->toDateTimeString())->toBe($claimedAt->toDateTimeString());
});

test('a member who queues again after losing a hold is told again', function () {
    Notification::fake();

    $member = User::factory()->create();
    $book = Book::factory()->create();

    // First time round: promoted, told, and the hold lapses uncollected.
    $hold = lapsedHoldFor($member, $book);
    $hold->forceFill(['notified_at' => now()->subDays(4)])->save();

    app(ExpireHold::class)->handle($hold);

    expect($hold->fresh()->status)->toBe(ReservationStatus::Expired);

    // They reserve the same book again. A new row, with a null claim.
    $second = Reservation::factory()->for($member)->for($book)->waiting()->create();

    expect($second->notified_at)->toBeNull();

    $freedCopy = BookCopy::query()->where('book_id', $book->getKey())->firstOrFail();
    $freedCopy->update(['status' => CopyStatus::OnLoan]);
    $loan = Loan::factory()->active()->create(['book_copy_id' => $freedCopy->getKey()]);

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    // The claim is per promotion, not per member, so this one goes through.
    expect($second->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($second->fresh()->notified_at)->not->toBeNull();

    Notification::assertSentTo($member, ReservationReadyNotification::class);
});

/*
|--------------------------------------------------------------------------
| 10. A send that fails for good hands its claim back
|--------------------------------------------------------------------------
|
| Claiming before sending makes a duplicate impossible and a miss possible.
| For "your book is ready to collect" the miss is the worse failure by far:
| the member is never told, expires_at runs down anyway, the hold lapses, and
| under the rule in docs/business-rules.md they are not re-queued. They lose
| the copy and their place in line with no trace.
|
| So the claim is released when the job gives up. These tests use a real
| queue, a real worker and a mail server that cannot be reached, because the
| claim is about what is true after the LAST attempt, not after the first.
*/

test('a ready-to-collect send that fails for good releases notified_at so a retry can send', function () {
    config(['queue.default' => 'database', 'mail.default' => 'failing']);
    config(['mail.mailers.failing' => [
        'transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1,
    ]]);

    $member = User::factory()->create();
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onLoan()->create(['book_id' => $book->getKey()]);
    $loan = Loan::factory()->active()->create(['book_copy_id' => $copy->getKey()]);
    $waiting = Reservation::factory()->for($member)->for($book)->waiting()->create();

    expect($waiting->notified_at)->toBeNull();

    app(ReturnBook::class)->handle($loan, User::factory()->librarian()->create());

    // The promotion is real, the member was claimed, and the work is sitting
    // on the queue rather than already delivered.
    expect($waiting->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($waiting->fresh()->copy_id)->toBe($copy->getKey())
        ->and($waiting->fresh()->notified_at)->not->toBeNull()
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // Work the mail job through all three attempts. The claim must still be
    // held while retries remain: releasing early would let a second worker
    // send while this one is merely between attempts.
    runQueueOnce();
    runQueueOnce();

    expect($waiting->fresh()->notified_at)->not->toBeNull()
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    $this->travel(61)->seconds();
    runQueueOnce();

    expect($waiting->fresh()->notified_at)->not->toBeNull()
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // The third attempt is the last the policy allows: this is the one that
    // gives up, and the claim comes back.
    $this->travel(301)->seconds();
    runQueueOnce();

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and($waiting->fresh()->notified_at)->toBeNull()
        // The hold itself is untouched: the copy is still being kept, and the
        // clock has not been reset to hide the delay.
        ->and($waiting->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($waiting->fresh()->copy_id)->toBe($copy->getKey())
        ->and($waiting->fresh()->expires_at)->not->toBeNull();
});

test('once the claim is released the member can actually be told', function () {
    Notification::fake();

    $member = User::factory()->create();
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onHold()->create(['book_id' => $book->getKey()]);

    // A hold that was claimed and then released: the state the test above
    // leaves behind.
    $reservation = Reservation::factory()->for($member)->holding($copy)->create();
    $reservation->forceFill(['notified_at' => null])->save();

    expect($reservation->fresh()->notified_at)->toBeNull()
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Ready);

    // A retry: the same event the first, failed, attempt came from.
    ReservationReady::dispatch($reservation->fresh());

    Notification::assertSentTo($member, ReservationReadyNotification::class);
    Notification::assertSentTimes(ReservationReadyNotification::class, 1);

    // And it is claimed again, so this retry cannot itself double-send.
    expect($reservation->fresh()->notified_at)->not->toBeNull();

    ReservationReady::dispatch($reservation->fresh());

    Notification::assertSentTimes(ReservationReadyNotification::class, 1);
});

test('a failed database-channel send does not release a claim the email satisfied', function () {
    $member = User::factory()->create();
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onHold()->create(['book_id' => $book->getKey()]);
    $reservation = Reservation::factory()->for($member)->holding($copy)->create();

    $notification = new ReservationReadyNotification($reservation->fresh());

    // The database channel is the one that failed. The email went out, so the
    // member HAS been told, and re-arming the claim would put a second email
    // in their inbox to repair a row they cannot see.
    $notification->shouldSend($member, 'database');
    $notification->failed(new RuntimeException('the notifications table is unavailable'));

    expect($reservation->fresh()->notified_at)->not->toBeNull();

    // The mail channel failing is the case that matters, and it does release.
    $notification->shouldSend($member, 'mail');
    $notification->failed(new RuntimeException('mail is down'));

    expect($reservation->fresh()->notified_at)->toBeNull();
});

test('a claim is not released for a hold that has since expired or been cancelled', function () {
    $member = User::factory()->create();
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onHold()->create(['book_id' => $book->getKey()]);
    $reservation = Reservation::factory()->for($member)->holding($copy)->create();

    $notification = new ReservationReadyNotification($reservation->fresh());

    // The hold lapsed while the job was retrying. There is nothing left to
    // tell this member about, so the column must stay as it is rather than
    // arming a "your book is ready" for a copy that has moved on.
    $reservation->forceFill(['status' => ReservationStatus::Expired])->save();

    expect($reservation->fresh()->notified_at)->not->toBeNull();

    $notification->shouldSend($member, 'mail');
    $notification->failed(new RuntimeException('mail is down'));

    expect($reservation->fresh()->notified_at)->not->toBeNull()
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Expired);
});
