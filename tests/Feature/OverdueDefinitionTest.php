<?php

use App\Actions\BorrowBook;
use App\Actions\RenewLoan;
use App\Enums\CopyStatus;
use App\Exceptions\MemberHasOverdueLoan;
use App\Http\Resources\LoanResource;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Overdue means one thing everywhere.
 *
 * Every caller that asks "is this loan overdue?" has to give the same answer
 * at the same instant: the is_overdue badge on the loans page, can_renew,
 * BorrowBook's refusal, and the overdue filter. The rule is Loan::isOverdue():
 * at least one calendar day past due_at on the library's clock, the same
 * measure a late fine uses.
 *
 * The case that used to split them is a loan due earlier today. Before this
 * was made one definition, the badge and BorrowBook compared raw timestamps,
 * so a loan due at 9am showed as overdue and blocked borrowing from 9:01am,
 * while renewal and the fine rule still called it on time until midnight.
 */

/**
 * Put the clock at a wall-clock moment on the library's own calendar.
 *
 * The library runs on Asia/Manila while timestamps are stored in UTC, so the
 * two disagree about which day it is for eight hours of every day. Tests here
 * set the time the way a member at the desk would read it.
 */
function atLibraryTime(string $moment): CarbonImmutable
{
    $time = CarbonImmutable::parse($moment, config('library.timezone'));

    Carbon::setTestNow($time);
    CarbonImmutable::setTestNow($time);

    return $time;
}

/**
 * A loan due at 9am on Monday 5 January 2026, still out and otherwise
 * renewable: never renewed, nobody waiting, nothing owed.
 */
function loanDueAt(string $moment): Loan
{
    return Loan::factory()
        ->for(User::factory()->create())
        ->for(BookCopy::factory()->onLoan()->create(), 'bookCopy')
        ->create([
            // Stored as the UTC instant the library wall-clock time refers to.
            // Without the explicit ->utc() the offset is dropped on write and
            // "9am Manila" would be saved as 9am UTC, eight hours adrift.
            'borrowed_at' => CarbonImmutable::parse($moment, config('library.timezone'))->subDays(14)->utc(),
            'due_at' => CarbonImmutable::parse($moment, config('library.timezone'))->utc(),
            'returned_at' => null,
            'renewals' => 0,
        ]);
}

/**
 * What every caller currently says about this loan, as one array.
 *
 * Each value comes from the real caller, not from a re-implementation of the
 * rule, so if one of them drifts back to comparing timestamps this disagrees.
 *
 * @return array<string, bool>
 */
function overdueAccordingToEveryCaller(Loan $loan): array
{
    $member = $loan->user;

    $request = Request::create('/my/loans');
    $request->setUserResolver(fn (): User => $member);

    $resource = (new LoanResource($loan))->toArray($request);

    return [
        'Loan::isOverdue()' => $loan->isOverdue(),
        'is_overdue badge' => $resource['is_overdue'],
        'overdue query scope' => Loan::query()->whereKey($loan->getKey())->overdue()->exists(),
        // can_renew is the inverse: an overdue loan is exactly one that cannot
        // be renewed, and this loan breaks no other renewal rule.
        'renewal refuses it' => app(RenewLoan::class)->refusalFor($loan, $member) !== null,
        'BorrowBook refuses it' => borrowIsRefusedAsOverdue($member),
    ];
}

/**
 * Whether BorrowBook turns this member away for having an overdue loan.
 *
 * Any other refusal would be a different bug, so it is allowed to surface
 * rather than being folded into a false.
 */
function borrowIsRefusedAsOverdue(User $member): bool
{
    $copy = BookCopy::factory()->for(Book::factory()->create())->create([
        'status' => CopyStatus::Available,
    ]);

    try {
        app(BorrowBook::class)->handle($member, $copy);

        return false;
    } catch (MemberHasOverdueLoan) {
        return true;
    }
}

test('a loan due earlier today is not overdue anywhere', function () {
    $loan = loanDueAt('2026-01-05 09:00');

    atLibraryTime('2026-01-05 15:00');

    // The scenario only tests anything if the due timestamp really has passed:
    // that is what a raw comparison would wrongly call overdue.
    expect($loan->due_at->isPast())->toBeTrue()
        ->and(overdueAccordingToEveryCaller($loan))->each->toBeFalse();
});

test('a loan due yesterday is overdue everywhere', function () {
    $loan = loanDueAt('2026-01-05 09:00');

    atLibraryTime('2026-01-06 09:00');

    expect(overdueAccordingToEveryCaller($loan))->each->toBeTrue();
});

test('a loan becomes overdue the moment the library calendar turns, not 24 hours later', function () {
    $loan = loanDueAt('2026-01-05 09:00');

    // One minute before midnight on the library's clock: still the due day.
    atLibraryTime('2026-01-05 23:59');
    expect($loan->isOverdue())->toBeFalse();

    // One minute after: the calendar has turned, so it is a day late, even
    // though only fifteen hours have passed since it was due.
    atLibraryTime('2026-01-06 00:01');
    expect($loan->isOverdue())->toBeTrue();
});

test('the overdue day is read on the library clock, not in UTC', function () {
    // 7am Tuesday in Manila is still 11pm Monday in UTC. The library has
    // turned the page; UTC has not. The loan was due Monday, so it is overdue.
    $loan = loanDueAt('2026-01-05 09:00');

    atLibraryTime('2026-01-06 07:00');

    expect(CarbonImmutable::now()->utc()->toDateString())->toBe('2026-01-05')
        ->and(overdueAccordingToEveryCaller($loan))->each->toBeTrue();
});

test('a returned loan is never overdue, however late it went back', function () {
    $loan = loanDueAt('2026-01-05 09:00');
    $loan->update(['returned_at' => CarbonImmutable::parse('2026-01-20 09:00', config('library.timezone'))]);

    atLibraryTime('2026-02-01 09:00');

    expect($loan->isOverdue())->toBeFalse()
        ->and($loan->daysOverdue())->toBeGreaterThan(0)
        ->and(Loan::query()->whereKey($loan->getKey())->overdue()->exists())->toBeFalse();
});

test('days_overdue counts calendar days on the library clock', function () {
    $loan = loanDueAt('2026-01-05 09:00');

    atLibraryTime('2026-01-08 15:00');

    $request = Request::create('/my/loans');
    $request->setUserResolver(fn (): User => $loan->user);

    expect((new LoanResource($loan))->toArray($request)['days_overdue'])->toBe(3);
});
