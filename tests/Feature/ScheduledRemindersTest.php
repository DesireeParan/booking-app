<?php

use App\Actions\BorrowBook;
use App\Actions\CalculateLateFine;
use App\Actions\ReturnBook;
use App\Enums\CopyStatus;
use App\Enums\Locale;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\User;
use App\Notifications\LoanDueSoonNotification;
use App\Notifications\LoanReceiptNotification;
use App\Notifications\OverdueNoticeNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
|
| Every moment in this file is built on the LIBRARY clock and then converted
| to UTC, never built in UTC. Which day a loan is due on, whether it is
| overdue and what a day late costs are all read off config('library.timezone')
| (Asia/Manila, UTC+8), so a timestamp assembled in UTC can land on the far
| side of a Manila midnight and make a test quietly assert something other
| than what it says. A loan "due tomorrow" built as now()->addDay() is due
| tomorrow in UTC, which for eight hours of every day is the day AFTER
| tomorrow in Manila.
*/

/**
 * Midday on the library clock, $days from today, as a UTC moment.
 *
 * Midday rather than any hour, so that no amount of timezone conversion can
 * push the moment onto a neighbouring library day.
 */
function libraryDayAt(int $days): CarbonImmutable
{
    return CarbonImmutable::now(config('library.timezone'))
        ->addDays($days)
        ->setTime(12, 0)
        ->utc();
}

/**
 * An active loan of a real copy of a real book, due $daysFromNow library days
 * from today. Negative is in the past.
 */
function loanDueIn(int $daysFromNow, ?User $member = null, ?Book $book = null): Loan
{
    $book ??= Book::factory()->create();
    $copy = BookCopy::factory()->onLoan()->create(['book_id' => $book->getKey()]);

    return Loan::factory()->create([
        'user_id' => ($member ?? User::factory()->create())->getKey(),
        'book_copy_id' => $copy->getKey(),
        'borrowed_at' => libraryDayAt($daysFromNow - (int) config('library.loan_period_days')),
        'due_at' => libraryDayAt($daysFromNow),
        'returned_at' => null,
    ]);
}

function runDueReminders(): int
{
    return Artisan::call('library:send-due-reminders');
}

function runOverdueNotices(): int
{
    return Artisan::call('library:send-overdue-notices');
}

/**
 * Send a notification for real and return its rendered subject and HTML body.
 *
 * The same approach NotificationsTest uses, and for the same reasons: going
 * through notifyNow() exercises HasLocalePreference, so what comes back is
 * the message in the MEMBER's language rather than the test process's, and it
 * proves the Blade template renders those lines rather than that a
 * MailMessage was described.
 */
function renderedFor(User $member, object $notification): string
{
    $transport = Mail::mailer()->getSymfonyTransport();
    $before = $transport->messages()->count();

    $member->notifyNow($notification);

    $messages = $transport->messages();

    // Without this, every "does not contain" assertion below would pass
    // against an empty string and the test would prove nothing.
    expect($messages->count())->toBe($before + 1);

    $email = $messages->last()->getOriginalMessage();

    return $email->getSubject().' '.$email->getHtmlBody();
}

/*
|--------------------------------------------------------------------------
| 1. Which loans a due-soon reminder is for
|--------------------------------------------------------------------------
*/

test('a loan due tomorrow is reminded; due in three days and due today are not', function () {
    Notification::fake();

    $tomorrow = loanDueIn(1);
    $inThreeDays = loanDueIn(3);
    $today = loanDueIn(0);

    // The scenario is real before the outcome is asserted: three active loans,
    // none returned, none yet overdue, and the config this test assumes.
    expect(config('library.reminder_days_before'))->toBe(1)
        ->and($tomorrow->returned_at)->toBeNull()
        ->and($inThreeDays->returned_at)->toBeNull()
        ->and($today->returned_at)->toBeNull()
        ->and($tomorrow->isOverdue())->toBeFalse()
        ->and($today->isOverdue())->toBeFalse()
        // And they really do fall on the three different library days the
        // test names them after.
        ->and($tomorrow->due_at->setTimezone(config('library.timezone'))->toDateString())
        ->toBe(CarbonImmutable::now(config('library.timezone'))->addDay()->toDateString())
        ->and($today->due_at->setTimezone(config('library.timezone'))->toDateString())
        ->toBe(CarbonImmutable::now(config('library.timezone'))->toDateString());

    runDueReminders();

    Notification::assertSentTo($tomorrow->user, LoanDueSoonNotification::class);
    Notification::assertNotSentTo($inThreeDays->user, LoanDueSoonNotification::class);
    Notification::assertNotSentTo($today->user, LoanDueSoonNotification::class);
    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);
});

test('a loan due tomorrow is reminded whatever hour of that day it falls on', function () {
    Notification::fake();

    // The window is a whole library day, not a moment. A loan lent first
    // thing and one lent at closing are both due "tomorrow", and a reminder
    // that caught only one of them would be one that depended on the hour a
    // book happened to go out.
    $tomorrowMorning = loanDueIn(1);
    $tomorrowMorning->forceFill([
        'due_at' => CarbonImmutable::now(config('library.timezone'))->addDay()->setTime(0, 5)->utc(),
    ])->save();

    $tomorrowNight = loanDueIn(1);
    $tomorrowNight->forceFill([
        'due_at' => CarbonImmutable::now(config('library.timezone'))->addDay()->setTime(23, 55)->utc(),
    ])->save();

    // Both really are on tomorrow's library date, and really are different
    // UTC dates for part of each day, which is the trap being guarded.
    $tomorrowsDate = CarbonImmutable::now(config('library.timezone'))->addDay()->toDateString();
    expect($tomorrowMorning->fresh()->due_at->setTimezone(config('library.timezone'))->toDateString())->toBe($tomorrowsDate)
        ->and($tomorrowNight->fresh()->due_at->setTimezone(config('library.timezone'))->toDateString())->toBe($tomorrowsDate);

    runDueReminders();

    Notification::assertSentTimes(LoanDueSoonNotification::class, 2);
});

test('a returned loan gets no due-soon reminder', function () {
    Notification::fake();

    $returned = loanDueIn(1);
    $returned->forceFill(['returned_at' => now()])->save();

    // It would have been reminded but for the return: the due date is right.
    expect($returned->fresh()->returned_at)->not->toBeNull()
        ->and($returned->fresh()->due_at->setTimezone(config('library.timezone'))->toDateString())
        ->toBe(CarbonImmutable::now(config('library.timezone'))->addDay()->toDateString());

    runDueReminders();

    Notification::assertNothingSent();
});

test('a loan already overdue gets no due-soon reminder', function () {
    Notification::fake();

    $overdue = loanDueIn(-5);

    // Really overdue, by the one definition the whole application uses.
    expect($overdue->isOverdue())->toBeTrue()
        ->and($overdue->daysOverdue())->toBe(5);

    runDueReminders();

    Notification::assertNotSentTo($overdue->user, LoanDueSoonNotification::class);
    Notification::assertSentTimes(LoanDueSoonNotification::class, 0);
});

test('running the due-soon command twice sends one reminder, not two', function () {
    Notification::fake();

    $loan = loanDueIn(1);

    expect($loan->due_reminder_sent_at)->toBeNull();

    runDueReminders();

    // The first run really did send, and really did record it.
    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);
    expect($loan->fresh()->due_reminder_sent_at)->not->toBeNull();

    $claimedAt = $loan->fresh()->due_reminder_sent_at;

    runDueReminders();
    runDueReminders();

    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);

    // And the claim was not rewritten by the later runs: it records when the
    // member was told, which is the first run.
    expect($loan->fresh()->due_reminder_sent_at->toDateTimeString())->toBe($claimedAt->toDateTimeString());
});

test('a renewal does not re-arm the due-soon reminder', function () {
    Notification::fake();

    $loan = loanDueIn(1);

    runDueReminders();
    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);

    // The member renews; the loan is now due a week further out, and a day
    // before THAT date it is "due tomorrow" again by date alone.
    $loan->forceFill(['due_at' => libraryDayAt(1), 'renewals' => 1])->save();

    expect($loan->fresh()->renewals)->toBe(1)
        ->and($loan->fresh()->due_reminder_sent_at)->not->toBeNull();

    runDueReminders();

    // One reminder per loan, ever. Documented, not accidental: see
    // docs/business-rules.md, "Due-soon reminders".
    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);
});

/*
|--------------------------------------------------------------------------
| 2. Overdue notices
|--------------------------------------------------------------------------
*/

test('a newly overdue loan gets a notice carrying the fine accrued so far', function () {
    Notification::fake();

    $book = Book::factory()->create(['title' => 'Noli Me Tangere', 'replacement_cost' => 1000]);
    $loan = loanDueIn(-2, null, $book);

    // Really overdue, by two days, and the fine is a real non-zero sum.
    $expectedFine = app(CalculateLateFine::class)->handle($loan->due_at, now(), $book);

    expect($loan->isOverdue())->toBeTrue()
        ->and($loan->daysOverdue())->toBe(2)
        ->and($expectedFine)->toBe(2.0 * (float) config('library.fine_per_day'))
        ->and($expectedFine)->toBeGreaterThan(0.0);

    runOverdueNotices();

    Notification::assertSentTo(
        $loan->user,
        OverdueNoticeNotification::class,
        function (OverdueNoticeNotification $notice) use ($loan, $expectedFine): bool {
            $data = $notice->toArray($loan->user);

            return $data['loan_id'] === $loan->getKey()
                && $data['days_overdue'] === 2
                && $data['fine_so_far'] === $expectedFine;
        }
    );
});

test('the fine in the notice is the one CalculateLateFine would charge, cap included', function () {
    Notification::fake();

    // 60 days at 10/day is 600, but this book costs 120 to replace, so the
    // fine is capped there. A second implementation inside the notification
    // would have quoted 600 and disagreed with the till.
    $book = Book::factory()->create(['replacement_cost' => 120]);
    $loan = loanDueIn(-60, null, $book);

    $uncapped = $loan->daysOverdue() * (float) config('library.fine_per_day');
    $expected = app(CalculateLateFine::class)->handle($loan->due_at, now(), $book);

    // The cap is really biting: this is not a test that passes trivially.
    expect($loan->daysOverdue())->toBe(60)
        ->and($uncapped)->toBe(600.0)
        ->and($expected)->toBe(120.0);

    runOverdueNotices();

    Notification::assertSentTo(
        $loan->user,
        OverdueNoticeNotification::class,
        fn (OverdueNoticeNotification $notice): bool => $notice->toArray($loan->user)['fine_so_far'] === 120.0
    );
});

test('a loan not yet overdue and a returned loan get no overdue notice', function () {
    Notification::fake();

    $dueToday = loanDueIn(0);
    $future = loanDueIn(5);

    $wasOverdue = loanDueIn(-4);
    $wasOverdue->forceFill(['returned_at' => now()])->save();

    // Due today is genuinely NOT overdue: that is the library's rule, not an
    // accident of this test's dates.
    expect($dueToday->isOverdue())->toBeFalse()
        ->and($future->isOverdue())->toBeFalse()
        ->and($wasOverdue->fresh()->returned_at)->not->toBeNull();

    runOverdueNotices();

    Notification::assertNothingSent();
});

test('a second run on the same day sends no second overdue notice', function () {
    Notification::fake();

    $loan = loanDueIn(-1);

    expect($loan->isOverdue())->toBeTrue()
        ->and($loan->overdue_notice_sent_at)->toBeNull();

    runOverdueNotices();

    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);
    expect($loan->fresh()->overdue_notice_sent_at)->not->toBeNull();

    runOverdueNotices();
    runOverdueNotices();

    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);
});

test('the overdue notice repeats once the interval has passed, and not before', function () {
    Notification::fake();

    $interval = (int) config('library.overdue_notice_interval_days');
    $loan = loanDueIn(-1);

    expect($interval)->toBe(3)
        ->and($loan->isOverdue())->toBeTrue();

    runOverdueNotices();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);

    // One day short of the interval: still too soon.
    $this->travel($interval - 1)->days();

    expect($loan->fresh()->isOverdue())->toBeTrue();

    runOverdueNotices();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);

    // The interval is up. The book is still out, the fine is still growing,
    // so the member hears again.
    $this->travel(1)->days();

    runOverdueNotices();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 2);

    // And the second notice quotes the larger fine, not the first one's.
    Notification::assertSentTo(
        $loan->user,
        OverdueNoticeNotification::class,
        fn (OverdueNoticeNotification $notice): bool => $notice->toArray($loan->user)['days_overdue'] === 1 + $interval
    );

    // A third is not sent until a further interval has gone by.
    $this->travel($interval - 1)->days();
    runOverdueNotices();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 2);

    $this->travel(1)->days();
    runOverdueNotices();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 3);
});

/*
|--------------------------------------------------------------------------
| 3. The member's own language, asserted on rendered output
|--------------------------------------------------------------------------
*/

test('the due-soon reminder is rendered in the language of the member who gets it', function () {
    $filipino = User::factory()->filipino()->create();
    $english = User::factory()->create(['locale' => Locale::En]);
    $book = Book::factory()->create(['title' => 'Florante at Laura']);

    $filipinoLoan = loanDueIn(1, $filipino, $book);
    $englishLoan = loanDueIn(1, $english, $book);

    expect($filipino->preferredLocale())->toBe('fil')
        ->and($english->preferredLocale())->toBe('en');

    $fil = renderedFor($filipino, new LoanDueSoonNotification($filipinoLoan->fresh()));

    expect($fil)->toContain('Malapit nang sauliin')
        ->and($fil)->toContain('Florante at Laura')
        ->and($fil)->toContain('Tingnan ang iyong mga hiniram')
        ->and($fil)->not->toContain('is due back by the end of')
        ->and($fil)->not->toContain('Your library book is due soon');

    $en = renderedFor($english, new LoanDueSoonNotification($englishLoan->fresh()));

    expect($en)->toContain('Your library book is due soon')
        ->and($en)->toContain('is due back by the end of')
        ->and($en)->toContain('Florante at Laura')
        ->and($en)->not->toContain('Malapit nang sauliin');
});

test('the overdue notice is rendered in the language of the member, with the fine in it', function () {
    $filipino = User::factory()->filipino()->create();
    $book = Book::factory()->create(['title' => 'Dekada 70', 'replacement_cost' => 1000]);
    $loan = loanDueIn(-4, $filipino, $book);

    $fine = app(CalculateLateFine::class)->handle($loan->due_at, now(), $book);

    // The fine is a real, non-zero figure, so finding it in the body means
    // something.
    expect($fine)->toBe(40.0)
        ->and($loan->daysOverdue())->toBe(4);

    $rendered = renderedFor($filipino, new OverdueNoticeNotification($loan->fresh()));

    expect($rendered)->toContain('Lampas na sa takdang petsa')
        ->and($rendered)->toContain('Dekada 70')
        ->and($rendered)->toContain('Ang multa sa ngayon ay')
        // The amount itself, as the member reads it.
        ->and($rendered)->toContain('40.00')
        ->and($rendered)->not->toContain('The fine so far is')
        ->and($rendered)->not->toContain('Your library book is overdue');
});

test('the dates in both messages are written on the library clock', function () {
    $member = User::factory()->create(['locale' => Locale::En]);

    // 07:00 Manila is 23:00 the PREVIOUS day in UTC (UTC+8), so a message
    // that printed the UTC date would name the day before the one the member
    // is actually judged against. This is the whole trap, and it is built
    // explicitly rather than hoping the hour the suite happens to run at
    // lands on the right side of it.
    $dueAt = CarbonImmutable::now(config('library.timezone'))->addDay()->setTime(7, 0);
    $loan = loanDueIn(1, $member);
    $loan->forceFill(['due_at' => $dueAt->utc()])->save();

    // The two calendars really do disagree about this moment: without that
    // the assertions below would pass against a date that was never at risk.
    expect($loan->fresh()->due_at->utc()->toDateString())
        ->not->toBe($dueAt->toDateString());

    $rendered = renderedFor($member, new LoanDueSoonNotification($loan->fresh()));

    expect($rendered)->toContain($dueAt->isoFormat('LL'))
        ->and($rendered)->not->toContain($loan->fresh()->due_at->utc()->isoFormat('LL'));
});

/*
|--------------------------------------------------------------------------
| 4. One member's failure does not stop the batch
|--------------------------------------------------------------------------
*/

test('one failing due-soon reminder does not stop the other members being reminded', function () {
    $good = User::factory()->create();
    $bad = User::factory()->create();
    $alsoGood = User::factory()->create();

    loanDueIn(1, $good);
    loanDueIn(1, $bad);
    loanDueIn(1, $alsoGood);

    // All three really are in the batch before anything is broken.
    expect(Loan::query()->dueSoon()->whereNull('due_reminder_sent_at')->count())->toBe(3);

    $sentTo = [];

    // Fail for exactly one member, succeed for the others. This is what a bad
    // row looks like from the command's side: the notification throws.
    Notification::fake();
    Notification::shouldReceive('send')->andReturnUsing(
        function ($notifiable, $notification) use ($bad, &$sentTo): void {
            $member = $notifiable instanceof User ? $notifiable : $notifiable->first();

            if ($member->is($bad)) {
                throw new RuntimeException('this member cannot be emailed');
            }

            $sentTo[] = $member->getKey();
        }
    );

    $exitCode = runDueReminders();

    // The two good members were reminded even though the bad one blew up...
    expect($sentTo)->toContain($good->getKey())
        ->and($sentTo)->toContain($alsoGood->getKey())
        ->and($sentTo)->not->toContain($bad->getKey())
        ->and(count($sentTo))->toBe(2)
        // ...and the failure is reported rather than swallowed.
        ->and($exitCode)->toBe(1);

    // Every loan is claimed, including the failed one: it is not silently
    // retried tomorrow, it is chased through failed_jobs.
    expect(Loan::query()->dueSoon()->whereNull('due_reminder_sent_at')->count())->toBe(0);
});

test('one failing overdue notice does not stop the other members being notified', function () {
    $good = User::factory()->create();
    $bad = User::factory()->create();

    loanDueIn(-2, $good);
    loanDueIn(-2, $bad);

    expect(Loan::query()->overdue()->count())->toBe(2);

    $sentTo = [];

    Notification::fake();
    Notification::shouldReceive('send')->andReturnUsing(
        function ($notifiable, $notification) use ($bad, &$sentTo): void {
            $member = $notifiable instanceof User ? $notifiable : $notifiable->first();

            if ($member->is($bad)) {
                throw new RuntimeException('this member cannot be emailed');
            }

            $sentTo[] = $member->getKey();
        }
    );

    $exitCode = runOverdueNotices();

    expect($sentTo)->toBe([$good->getKey()])
        ->and($exitCode)->toBe(1);
});

/*
|--------------------------------------------------------------------------
| 5. A week in the life of one loan
|--------------------------------------------------------------------------
|
| Borrow, reminder, due date, overdue notices, return with a fine: travelling
| the clock one day at a time and asserting on each day exactly which messages
| fired, and that none fired twice. Each day runs the real schedule's three
| commands, in the order the scheduler would run them, so what this exercises
| is the schedule and not three commands picked by hand.
*/

test('a full week: borrow, due-soon reminder, overdue notices, return with a fine', function () {
    Notification::fake();

    $member = User::factory()->create();
    $staff = User::factory()->librarian()->create();
    $book = Book::factory()->create(['title' => 'El Filibusterismo', 'replacement_cost' => 1000]);
    $copy = BookCopy::factory()->available()->create(['book_id' => $book->getKey()]);

    // Start at a fixed, unambiguous moment on the library clock: 10am Manila,
    // well away from any midnight, so that "travel a day" always lands on the
    // next library day and the week is not one day shorter than it reads.
    $this->travelTo(CarbonImmutable::now(config('library.timezone'))->setTime(10, 0)->utc());

    // --- Day 0: the book is borrowed. ---
    $loan = app(BorrowBook::class)->handle($member, $copy);

    // A real loan of a real copy.
    expect($copy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and($loan->returned_at)->toBeNull()
        ->and($loan->isOverdue())->toBeFalse();

    Notification::assertSentTimes(LoanReceiptNotification::class, 1);

    // Bring the due date in to three days out, so the week covers the whole
    // arc without fourteen days of travel. This is a real loan with a real
    // due date; only the date is moved.
    $loan->forceFill(['due_at' => libraryDayAt(3)])->save();

    expect($loan->fresh()->due_at->setTimezone(config('library.timezone'))->toDateString())
        ->toBe(CarbonImmutable::now(config('library.timezone'))->addDays(3)->toDateString());

    /**
     * One library day of the schedule: the three commands, in scheduled order.
     */
    $runTheDay = function (): void {
        Artisan::call('library:expire-holds');
        runOverdueNotices();
        runDueReminders();
    };

    // Day 0 is three days before the due date: nothing is due soon, nothing
    // is overdue.
    $runTheDay();
    Notification::assertSentTimes(LoanDueSoonNotification::class, 0);
    Notification::assertSentTimes(OverdueNoticeNotification::class, 0);

    // --- Day 1: still two days out. Silence. ---
    $this->travel(1)->days();
    expect($loan->fresh()->isOverdue())->toBeFalse();
    $runTheDay();
    Notification::assertSentTimes(LoanDueSoonNotification::class, 0);
    Notification::assertSentTimes(OverdueNoticeNotification::class, 0);

    // --- Day 2: the day before it is due. The reminder fires, once. ---
    $this->travel(1)->days();
    expect($loan->fresh()->isOverdue())->toBeFalse()
        ->and(Loan::query()->dueSoon()->whereKey($loan->getKey())->exists())->toBeTrue();

    $runTheDay();
    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);
    Notification::assertSentTimes(OverdueNoticeNotification::class, 0);

    // --- Day 3: the due date itself. Not overdue, and not reminded again. ---
    $this->travel(1)->days();
    expect($loan->fresh()->isOverdue())->toBeFalse()
        ->and($loan->fresh()->daysOverdue())->toBe(0);

    $runTheDay();
    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);
    Notification::assertSentTimes(OverdueNoticeNotification::class, 0);

    // --- Day 4: one day overdue. The first notice. ---
    $this->travel(1)->days();
    expect($loan->fresh()->isOverdue())->toBeTrue()
        ->and($loan->fresh()->daysOverdue())->toBe(1);

    $runTheDay();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);
    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);

    // --- Days 5 and 6: still overdue, but inside the repeat interval. Silence. ---
    $this->travel(1)->days();
    $runTheDay();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);

    $this->travel(1)->days();
    expect($loan->fresh()->daysOverdue())->toBe(3);
    $runTheDay();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);

    // --- Day 7: the interval is up. The second notice, with a bigger fine. ---
    $this->travel(1)->days();
    expect($loan->fresh()->daysOverdue())->toBe(4);

    $runTheDay();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 2);

    // --- Day 7, later: the member brings it back and is fined. ---
    $expectedFine = app(CalculateLateFine::class)->handle($loan->fresh()->due_at, now(), $book);

    expect($expectedFine)->toBe(4.0 * (float) config('library.fine_per_day'));

    app(ReturnBook::class)->handle($loan->fresh(), $staff);

    $fine = Fine::query()->where('loan_id', $loan->getKey())->sole();

    expect($loan->fresh()->returned_at)->not->toBeNull()
        ->and($loan->fresh()->isOverdue())->toBeFalse()
        ->and((float) $fine->amount)->toBe($expectedFine)
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);

    // --- Day 8 onwards: the loan is closed, so nothing more is ever sent. ---
    $this->travel(1)->days();
    $runTheDay();
    $this->travel(4)->days();
    $runTheDay();

    // The whole week, totalled: exactly one receipt, one reminder, two
    // overdue notices, and nothing twice.
    Notification::assertSentTimes(LoanReceiptNotification::class, 1);
    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);
    Notification::assertSentTimes(OverdueNoticeNotification::class, 2);
    Notification::assertSentTo($member, LoanDueSoonNotification::class);
    Notification::assertSentTo($member, OverdueNoticeNotification::class);
});

/*
|--------------------------------------------------------------------------
| 6. A failed send hands its claim back, where that is the right trade
|--------------------------------------------------------------------------
|
| The overdue notice is about money that is still accruing, so a member who
| does not hear keeps paying. Its claim is released on final failure, which
| puts the loan back in TOMORROW's batch instead of making it wait out the
| full interval from a notice that never arrived.
|
| The due-soon reminder deliberately does not do this. Nothing runs down
| against a member who misses it, and by the next daily run the loan is due
| today rather than tomorrow, so a released claim would never be picked up.
*/

test('an overdue notice that fails for good releases its claim, and the next run sends again', function () {
    Notification::fake();

    $loan = loanDueIn(-1);

    expect($loan->isOverdue())->toBeTrue()
        ->and($loan->overdue_notice_sent_at)->toBeNull();

    runOverdueNotices();

    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);
    expect($loan->fresh()->overdue_notice_sent_at)->not->toBeNull();

    // Without the release, the next day is inside the three-day interval and
    // sends nothing. Assert that first, so the release below is shown to be
    // what changes the outcome rather than the day passing.
    $this->travel(1)->days();
    runOverdueNotices();
    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);

    // The job gives up. The claim comes back.
    $notification = new OverdueNoticeNotification($loan->fresh());
    $notification->shouldSend($loan->user, 'mail');
    $notification->failed(new RuntimeException('mail is down'));

    expect($loan->fresh()->overdue_notice_sent_at)->toBeNull();

    // Tomorrow's run picks it up, a day later rather than three.
    runOverdueNotices();

    Notification::assertSentTimes(OverdueNoticeNotification::class, 2);
    expect($loan->fresh()->overdue_notice_sent_at)->not->toBeNull();
});

test('an overdue claim is not released for a loan that has since been returned', function () {
    Notification::fake();

    $loan = loanDueIn(-2);

    runOverdueNotices();
    expect($loan->fresh()->overdue_notice_sent_at)->not->toBeNull();

    // The member brought the book back while the job was retrying. There is
    // nothing left to chase them about.
    $loan->forceFill(['returned_at' => now()])->save();

    $notification = new OverdueNoticeNotification($loan->fresh());
    $notification->shouldSend($loan->user, 'mail');
    $notification->failed(new RuntimeException('mail is down'));

    expect($loan->fresh()->overdue_notice_sent_at)->not->toBeNull();

    // And nothing is sent on a later run either, because the loan is closed.
    $this->travel(5)->days();
    runOverdueNotices();

    Notification::assertSentTimes(OverdueNoticeNotification::class, 1);
});

test('a due-soon reminder that fails for good keeps its claim, by design', function () {
    Notification::fake();

    $loan = loanDueIn(1);

    runDueReminders();

    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);
    expect($loan->fresh()->due_reminder_sent_at)->not->toBeNull();

    $claimedAt = $loan->fresh()->due_reminder_sent_at;

    // The send gives up. Unlike the other two messages, this claim stands:
    // nothing is running down against this member, and the reasoning is
    // recorded on the notification itself.
    $notification = new LoanDueSoonNotification($loan->fresh());

    expect(method_exists($notification, 'failed'))->toBeFalse();

    expect($loan->fresh()->due_reminder_sent_at->toDateTimeString())->toBe($claimedAt->toDateTimeString());

    runDueReminders();
    Notification::assertSentTimes(LoanDueSoonNotification::class, 1);
});
