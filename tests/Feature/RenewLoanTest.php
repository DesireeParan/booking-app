<?php

use App\Actions\CalculateLateFine;
use App\Actions\RenewLoan;
use App\Enums\ReservationStatus;
use App\Exceptions\RenewalBookIsWanted;
use App\Exceptions\RenewalLimitReached;
use App\Exceptions\RenewalLoanOverdue;
use App\Exceptions\RenewalLoanReturned;
use App\Exceptions\RenewalMemberHasUnpaidFine;
use App\Exceptions\RenewalRefused;
use App\Http\Requests\RenewLoanAtDeskRequest;
use App\Http\Requests\RenewMyLoanRequest;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Route;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;

uses(MakesGraphQLRequests::class);

const RENEW_LOAN_MUTATION = /** @lang GraphQL */ '
    mutation ($loanId: ID!) {
        renewLoan(loanId: $loanId) {
            id
            renewals
            due_at
        }
    }
';

/**
 * A loan that every renewal rule is happy with: out, due in 11 days, never
 * renewed, with nobody waiting and nothing owed.
 */
function renewableLoan(?User $member = null): Loan
{
    return Loan::factory()
        ->for($member ?? User::factory()->create())
        ->for(BookCopy::factory()->onLoan()->create(), 'bookCopy')
        ->active()
        ->create();
}

/**
 * A loan that exactly one renewal rule refuses, and the exception that rule throws.
 *
 * @return array{0: Loan, 1: class-string<RenewalRefused>}
 */
function loanThatCannotBeRenewed(string $reason): array
{
    $loan = renewableLoan();

    switch ($reason) {
        case 'already renewed once':
            $loan->update(['renewals' => 1]);

            return [$loan, RenewalLimitReached::class];

        case 'overdue':
            $loan->update(['borrowed_at' => now()->subDays(20), 'due_at' => now()->subDays(6)]);

            return [$loan, RenewalLoanOverdue::class];

        case 'a member is waiting for the book':
            Reservation::factory()->waiting()->create(['book_id' => $loan->bookCopy->book_id]);

            return [$loan, RenewalBookIsWanted::class];

        case 'the copy is held for another member':
            Reservation::factory()->holding($loan->bookCopy)->create();

            return [$loan, RenewalBookIsWanted::class];

        case 'the member has an unpaid fine on another loan':
            Fine::factory()->unpaid()->for(Loan::factory()->for($loan->user)->returned()->create())->create();

            return [$loan, RenewalMemberHasUnpaidFine::class];

        case 'returned':
            $loan->update(['returned_at' => now()->subDay()]);

            return [$loan, RenewalLoanReturned::class];
    }

    throw new InvalidArgumentException("Unknown scenario [{$reason}].");
}

dataset('refused renewals', [
    'already renewed once' => ['already renewed once'],
    'overdue' => ['overdue'],
    'a member is waiting for the book' => ['a member is waiting for the book'],
    'the copy is held for another member' => ['the copy is held for another member'],
    'the member has an unpaid fine on another loan' => ['the member has an unpaid fine on another loan'],
    'returned' => ['returned'],
]);

/*
|--------------------------------------------------------------------------
| The action
|--------------------------------------------------------------------------
*/

test('a renewable loan is extended by 7 days from its current due date and renewals becomes 1', function () {
    $loan = renewableLoan();
    $originalDueAt = $loan->due_at->copy();

    $renewed = app(RenewLoan::class)->handle($loan, $loan->user);

    expect($renewed->renewals)->toBe(1)
        ->and($renewed->due_at->equalTo($originalDueAt->copy()->addDays(7)))->toBeTrue()
        ->and($loan->fresh()->renewals)->toBe(1)
        ->and($loan->fresh()->due_at->equalTo($originalDueAt->copy()->addDays(7)))->toBeTrue();
});

test('renewing early does not cost the member the days they had left: the 7 days go on the due date, not on today', function () {
    $loan = renewableLoan();
    $loan->update(['due_at' => now()->addDays(10)]);
    $originalDueAt = $loan->fresh()->due_at;

    $renewed = app(RenewLoan::class)->handle($loan, $loan->user);

    // Counted from today it would be due in 7 days, three days sooner than
    // before the member asked.
    expect($renewed->due_at->equalTo($originalDueAt->copy()->addDays(7)))->toBeTrue()
        ->and($renewed->due_at->greaterThan(now()->addDays(16)))->toBeTrue();
});

test('renewing leaves the copy and the loan dates alone apart from the due date and the count', function () {
    $loan = renewableLoan();
    $before = $loan->fresh();

    app(RenewLoan::class)->handle($loan, $loan->user);

    $after = $loan->fresh();

    expect($after->borrowed_at->equalTo($before->borrowed_at))->toBeTrue()
        ->and($after->returned_at)->toBeNull()
        ->and($after->bookCopy->status)->toBe($before->bookCopy->status)
        ->and($after->user_id)->toBe($before->user_id);
});

test('a second renewal is refused', function () {
    $loan = renewableLoan();
    $action = app(RenewLoan::class);

    $action->handle($loan, $loan->user);
    $dueAfterFirst = $loan->fresh()->due_at;

    expect(fn () => $action->handle($loan, $loan->user))->toThrow(RenewalLimitReached::class);

    expect($loan->fresh()->renewals)->toBe(1)
        ->and($loan->fresh()->due_at->equalTo($dueAfterFirst))->toBeTrue();
});

test('every rule refuses with its own exception and nothing is written', function (string $reason) {
    [$loan, $exception] = loanThatCannotBeRenewed($reason);
    $before = $loan->fresh()->only(['due_at', 'renewals', 'returned_at', 'updated_at']);

    expect(fn () => app(RenewLoan::class)->handle($loan, $loan->user))->toThrow($exception);

    expect($loan->fresh()->only(['due_at', 'renewals', 'returned_at', 'updated_at']))->toEqual($before)
        ->and($loan->bookCopy->fresh()->status)->toBe($loan->bookCopy->status);
})->with('refused renewals');

test('the refusal is the first rule that fails, in the documented order', function () {
    // Returned, renewed already, overdue, wanted and fined all at once: the
    // loan being returned is the rule that speaks.
    [$loan] = loanThatCannotBeRenewed('overdue');
    $loan->update(['renewals' => 1, 'returned_at' => now()->subDay()]);
    Reservation::factory()->waiting()->create(['book_id' => $loan->bookCopy->book_id]);

    expect(fn () => app(RenewLoan::class)->handle($loan, $loan->user))->toThrow(RenewalLoanReturned::class);

    $loan->update(['returned_at' => null]);

    expect(fn () => app(RenewLoan::class)->handle($loan, $loan->user))->toThrow(RenewalLimitReached::class);

    $loan->update(['renewals' => 0]);

    expect(fn () => app(RenewLoan::class)->handle($loan, $loan->user))->toThrow(RenewalLoanOverdue::class);

    $loan->update(['due_at' => now()->addDays(3)]);

    expect(fn () => app(RenewLoan::class)->handle($loan, $loan->user))->toThrow(RenewalBookIsWanted::class);
});

test('the action re-reads the loan: a stale model that still looks renewable is not trusted', function () {
    $loan = renewableLoan();
    $stale = Loan::query()->findOrFail($loan->id);

    Loan::query()->whereKey($loan->id)->update(['renewals' => 1]);

    expect(fn () => app(RenewLoan::class)->handle($stale, $loan->user))->toThrow(RenewalLimitReached::class);
});

/*
|--------------------------------------------------------------------------
| What does and does not count
|--------------------------------------------------------------------------
*/

test('what counts as someone waiting', function (string $situation, bool $refused) {
    $loan = renewableLoan();
    $bookId = $loan->bookCopy->book_id;
    $otherCopy = BookCopy::factory()->onHold()->create(['book_id' => $bookId]);

    match ($situation) {
        'a waiting reservation for the book' => Reservation::factory()->waiting()->create(['book_id' => $bookId]),
        'a waiting reservation for a different book' => Reservation::factory()->waiting()->create(),
        'the borrower own waiting reservation for the book' => Reservation::factory()->waiting()->create(['book_id' => $bookId, 'user_id' => $loan->user_id]),
        'a ready reservation holding this copy for someone else' => Reservation::factory()->holding($loan->bookCopy)->create(),
        'a ready reservation holding another copy of the book' => Reservation::factory()->holding($otherCopy)->create(),
        'a ready reservation holding this copy for the borrower' => Reservation::factory()->holding($loan->bookCopy)->create(['user_id' => $loan->user_id]),
        'a finished reservation that still names this copy' => collect([ReservationStatus::Fulfilled, ReservationStatus::Expired, ReservationStatus::Cancelled])
            ->each(fn (ReservationStatus $status) => Reservation::factory()->holding($loan->bookCopy)->create(['status' => $status])),
        'a fulfilled reservation' => Reservation::factory()->waiting()->create(['book_id' => $bookId, 'status' => ReservationStatus::Fulfilled]),
        'a cancelled reservation' => Reservation::factory()->waiting()->create(['book_id' => $bookId, 'status' => ReservationStatus::Cancelled]),
        'an expired reservation' => Reservation::factory()->waiting()->create(['book_id' => $bookId, 'status' => ReservationStatus::Expired]),
    };

    $refusal = app(RenewLoan::class)->refusalFor($loan, $loan->user);

    expect($refusal instanceof RenewalBookIsWanted)->toBe($refused)
        ->and($refusal === null)->toBe(! $refused);
})->with([
    'a waiting reservation for the book' => ['a waiting reservation for the book', true],
    'a ready reservation holding this copy for someone else' => ['a ready reservation holding this copy for someone else', true],
    'a waiting reservation for a different book' => ['a waiting reservation for a different book', false],
    'the borrower own waiting reservation for the book' => ['the borrower own waiting reservation for the book', false],
    'a ready reservation holding another copy of the book' => ['a ready reservation holding another copy of the book', false],
    'a ready reservation holding this copy for the borrower' => ['a ready reservation holding this copy for the borrower', false],
    'a finished reservation that still names this copy' => ['a finished reservation that still names this copy', false],
    'a fulfilled reservation' => ['a fulfilled reservation', false],
    'a cancelled reservation' => ['a cancelled reservation', false],
    'an expired reservation' => ['an expired reservation', false],
]);

test('only an unpaid fine blocks a renewal, and a paid one does not', function () {
    $loan = renewableLoan();
    $past = Loan::factory()->for($loan->user)->returned()->create();

    $paid = Fine::factory()->paid()->for($past)->create();

    expect(app(RenewLoan::class)->refusalFor($loan, $loan->user))->toBeNull();

    $paid->update(['paid_at' => null]);

    expect(app(RenewLoan::class)->refusalFor($loan, $loan->user))->toBeInstanceOf(RenewalMemberHasUnpaidFine::class);
});

test("another member's unpaid fine does not block this member", function () {
    $loan = renewableLoan();
    Fine::factory()->unpaid()->for(Loan::factory()->returned()->create())->create();

    expect(app(RenewLoan::class)->refusalFor($loan, $loan->user))->toBeNull();
});

test('overdue is counted in calendar days on the library clock, as a fine is', function (string $now, string $dueAt, bool $refused) {
    // Asia/Manila is UTC+8, so 2026-12-07 07:00 UTC is 15:00 on the 7th there.
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));

    $loan = renewableLoan();
    $loan->update(['borrowed_at' => now()->subDays(14), 'due_at' => CarbonImmutable::parse($dueAt, 'UTC')]);

    $refusal = app(RenewLoan::class)->refusalFor($loan->fresh(), $loan->user);

    expect($refusal instanceof RenewalLoanOverdue)->toBe($refused);
    // The two measures agree: late for renewal exactly when a return would be fined.
    expect(app(CalculateLateFine::class)->daysLate($loan->fresh()->due_at, now()) > 0)->toBe($refused);
})->with([
    // Due 09:00 on the 7th in Manila (01:00 UTC). It is 15:00 that same day: past the
    // timestamp, but not a day late, so not overdue.
    'due earlier the same library day' => ['2026-12-07 07:00:00', '2026-12-07 01:00:00', false],
    // Due 23:00 on the 6th in Manila (15:00 UTC), now 15:00 on the 7th: only 16 hours
    // late, but a different calendar day, so a fine of one day and a refusal.
    'due the previous library day' => ['2026-12-07 07:00:00', '2026-12-06 15:00:00', true],
    // Due 07:00 on the 7th in Manila (23:00 UTC on the 6th), now 09:00 on the 7th in
    // Manila (01:00 UTC on the 7th). UTC dates differ, the library's calendar says
    // the same day: not overdue.
    'same library day although the UTC dates differ' => ['2026-12-07 01:00:00', '2026-12-06 23:00:00', false],
    // Due 18:00 on the 6th in Manila (10:00 UTC), now 01:00 on the 7th in Manila
    // (17:00 UTC on the 6th). The same date in UTC, a day apart on the library's
    // calendar: overdue.
    'a library day late although the UTC dates match' => ['2026-12-06 17:00:00', '2026-12-06 10:00:00', true],
    'due in the future' => ['2026-12-07 07:00:00', '2026-12-10 07:00:00', false],
]);

/*
|--------------------------------------------------------------------------
| Messages
|--------------------------------------------------------------------------
*/

test('each refusal is worded in the language of the person asking', function (string $reason) {
    [$loan] = loanThatCannotBeRenewed($reason);
    $english = User::factory()->create(['locale' => 'en']);
    $filipino = User::factory()->create(['locale' => 'fil']);

    $inEnglish = app(RenewLoan::class)->refusalFor($loan, $english)->getMessage();
    $inFilipino = app(RenewLoan::class)->refusalFor($loan, $filipino)->getMessage();

    $strings = fn (string $file): array => array_map(
        fn (string $text): string => str_replace(':limit', (string) config('library.max_renewals'), $text),
        json_decode(file_get_contents(lang_path($file)), true),
    );

    // A missing Filipino string would fall back to English and fail the first line.
    // The borrower's own language plays no part: the actor is the reader.
    expect($inFilipino)->not->toBe($inEnglish)
        ->and($strings('en.json'))->toContain($inEnglish)
        ->and($strings('fil.json'))->toContain($inFilipino);
})->with('refused renewals');

/*
|--------------------------------------------------------------------------
| The member's own route
|--------------------------------------------------------------------------
*/

test('a guest posting to the renew route is sent to the login page', function () {
    $loan = renewableLoan();

    $this->post(route('my.loans.renew', $loan))->assertRedirect(route('login'));

    expect($loan->fresh()->renewals)->toBe(0);
});

test('a member renews their own loan', function () {
    $loan = renewableLoan();
    $originalDueAt = $loan->due_at->copy();

    $this->actingAs($loan->user)
        ->from(route('my.loans.index'))
        ->post(route('my.loans.renew', $loan))
        ->assertRedirect(route('my.loans.index'))
        ->assertSessionHas('success', 'Loan renewed.')
        ->assertSessionHasNoErrors();

    expect($loan->fresh()->renewals)->toBe(1)
        ->and($loan->fresh()->due_at->equalTo($originalDueAt->copy()->addDays(7)))->toBeTrue();
});

test('a refused renewal shows the reason as an error on the loan and writes nothing', function (string $reason) {
    [$loan] = loanThatCannotBeRenewed($reason);
    $before = $loan->fresh()->only(['due_at', 'renewals', 'returned_at']);

    $this->actingAs($loan->user)
        ->post(route('my.loans.renew', $loan))
        ->assertSessionHasErrors('loan');

    expect($loan->fresh()->only(['due_at', 'renewals', 'returned_at']))->toEqual($before);
})->with('refused renewals');

test("member A cannot renew member B's loan through the web route", function () {
    $loan = renewableLoan();

    $this->actingAs(User::factory()->create())
        ->post(route('my.loans.renew', $loan))
        ->assertForbidden();

    expect($loan->fresh()->renewals)->toBe(0);
});

test('a librarian cannot use the member route to renew somebody else’s loan', function () {
    $loan = renewableLoan();

    $this->actingAs(User::factory()->librarian()->create())
        ->post(route('my.loans.renew', $loan))
        ->assertForbidden();

    expect($loan->fresh()->renewals)->toBe(0);
});

test('the renew route refuses a loan id that is not a number, and a loan that does not exist', function (string $id) {
    $this->actingAs(User::factory()->create())
        ->post("/my/loans/{$id}/renew")
        ->assertNotFound();
})->with(['letters' => 'abc', 'too large for a bigint' => '99999999999999999999', 'does not exist' => '999999']);

test('the renew form requests apply the policy even without the route middleware', function (string $who, bool $memberRoute, bool $deskRoute) {
    $loan = renewableLoan();
    $user = match ($who) {
        'owner' => $loan->user,
        'member' => User::factory()->create(),
        'librarian' => User::factory()->librarian()->create(),
        'admin' => User::factory()->admin()->create(),
    };

    $authorize = function (string $class) use ($loan, $user): bool {
        $request = new $class;
        $request->setUserResolver(fn () => $user);
        $request->setRouteResolver(function () use ($request, $loan) {
            $route = new Route('POST', '/loans/{loan}/renew', []);
            $route->bind($request);
            $route->setParameter('loan', $loan);

            return $route;
        });

        return $request->authorize();
    };

    expect($authorize(RenewMyLoanRequest::class))->toBe($memberRoute)
        ->and($authorize(RenewLoanAtDeskRequest::class))->toBe($deskRoute);
})->with([
    'the owner' => ['owner', true, false],
    'another member' => ['member', false, false],
    'a librarian' => ['librarian', false, true],
    'an admin' => ['admin', false, true],
]);

/*
|--------------------------------------------------------------------------
| The desk
|--------------------------------------------------------------------------
*/

test('staff renew a member’s loan at the desk', function (string $role) {
    $loan = renewableLoan();
    $originalDueAt = $loan->due_at->copy();

    $this->actingAs(User::factory()->{$role}()->create())
        ->from(route('desk.return'))
        ->post(route('desk.loans.renew', $loan))
        ->assertRedirect(route('desk.return'))
        ->assertSessionHas('success', 'Loan renewed.')
        ->assertSessionHasNoErrors();

    expect($loan->fresh()->renewals)->toBe(1)
        ->and($loan->fresh()->due_at->equalTo($originalDueAt->copy()->addDays(7)))->toBeTrue();
})->with(['librarian', 'admin']);

test('a member gets 403 on the desk renew route, even for their own loan', function () {
    $loan = renewableLoan();

    $this->actingAs($loan->user)
        ->post(route('desk.loans.renew', $loan))
        ->assertForbidden();

    expect($loan->fresh()->renewals)->toBe(0);
});

test('staff are held to every rule: the desk refuses what the member would be refused', function (string $reason, string $role) {
    [$loan] = loanThatCannotBeRenewed($reason);
    $before = $loan->fresh()->only(['due_at', 'renewals', 'returned_at']);

    $this->actingAs(User::factory()->{$role}()->create())
        ->post(route('desk.loans.renew', $loan))
        ->assertSessionHasErrors('loan_id');

    expect($loan->fresh()->only(['due_at', 'renewals', 'returned_at']))->toEqual($before);
})->with('refused renewals')->with(['librarian', 'admin']);

test('a refusal at the desk is worded in the librarian’s language, not the member’s', function () {
    [$loan] = loanThatCannotBeRenewed('overdue');
    $loan->user->update(['locale' => 'en']);
    $librarian = User::factory()->librarian()->create(['locale' => 'fil']);

    $this->actingAs($librarian)
        ->post(route('desk.loans.renew', $loan))
        ->assertSessionHasErrors(['loan_id' => 'Lampas na sa takdang petsa ng pagsauli ang hiram na ito, kaya hindi ito mai-renew. Pakisauli ang aklat.']);
});

/*
|--------------------------------------------------------------------------
| GraphQL
|--------------------------------------------------------------------------
*/

test('a guest is rejected by the renewLoan mutation', function () {
    $loan = renewableLoan();

    $this->graphQL(RENEW_LOAN_MUTATION, ['loanId' => $loan->id])
        ->assertGraphQLErrorMessage('Unauthenticated.');

    expect($loan->fresh()->renewals)->toBe(0);
});

test('a member renews their own loan through renewLoan, which does the same work as the page', function () {
    $loan = renewableLoan();
    $originalDueAt = $loan->due_at->copy();

    $this->actingAs($loan->user)
        ->graphQL(RENEW_LOAN_MUTATION, ['loanId' => $loan->id])
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.renewLoan.id', (string) $loan->id)
        ->assertJsonPath('data.renewLoan.renewals', 1)
        ->assertJsonPath('data.renewLoan.due_at', $originalDueAt->copy()->addDays(7)->format('Y-m-d H:i:s'));

    expect($loan->fresh()->renewals)->toBe(1);
});

test("member A cannot renew member B's loan through GraphQL", function () {
    $loan = renewableLoan();

    $this->actingAs(User::factory()->create())
        ->graphQL(RENEW_LOAN_MUTATION, ['loanId' => $loan->id])
        ->assertGraphQLErrorMessage('This action is unauthorized.');

    expect($loan->fresh()->renewals)->toBe(0);
});

test('renewLoan gives the same answer for a loan that does not exist as for one that is not yours', function () {
    $this->actingAs(User::factory()->create())
        ->graphQL(RENEW_LOAN_MUTATION, ['loanId' => 999999])
        ->assertGraphQLErrorMessage('This action is unauthorized.');
});

test('renewLoan reports a refusal as an error carrying the reason, and writes nothing', function (string $reason) {
    [$loan, $exception] = loanThatCannotBeRenewed($reason);
    $before = $loan->fresh()->only(['due_at', 'renewals', 'returned_at']);
    $expected = app(RenewLoan::class)->refusalFor($loan, $loan->user)->getMessage();

    expect($expected)->not->toBe('');

    $this->actingAs($loan->user)
        ->graphQL(RENEW_LOAN_MUTATION, ['loanId' => $loan->id])
        ->assertGraphQLErrorMessage($expected);

    expect($loan->fresh()->only(['due_at', 'renewals', 'returned_at']))->toEqual($before)
        ->and(is_subclass_of($exception, RenewalRefused::class))->toBeTrue();
})->with('refused renewals');

test('a librarian is not let through renewLoan for a member’s loan: that mutation is the member’s own', function () {
    $loan = renewableLoan();

    $this->actingAs(User::factory()->librarian()->create())
        ->graphQL(RENEW_LOAN_MUTATION, ['loanId' => $loan->id])
        ->assertGraphQLErrorMessage('This action is unauthorized.');

    expect($loan->fresh()->renewals)->toBe(0);
});

/*
|--------------------------------------------------------------------------
| can_renew asks the action
|--------------------------------------------------------------------------
*/

/**
 * The flag and reason the member's loans page shows for one loan.
 *
 * @return array{can_renew: bool, renewal_refusal: ?string}
 */
function flagShownFor(Loan $loan): array
{
    $page = test()->actingAs($loan->user)->get(route('my.loans.index'))->assertOk()->viewData('page');

    $row = collect($page['props']['loans']['data'])->firstWhere('id', $loan->id);

    return ['can_renew' => $row['can_renew'], 'renewal_refusal' => $row['renewal_refusal']];
}

test('the can_renew flag always matches what RenewLoan then actually allows', function (string $reason) {
    // One situation per rule, plus the happy path below. For each, read the
    // flag off the real page first, and only then ask the action to renew.
    [$loan] = loanThatCannotBeRenewed($reason);

    $shown = flagShownFor($loan);

    $allowed = true;

    try {
        app(RenewLoan::class)->handle($loan, $loan->user);
    } catch (RenewalRefused $refusal) {
        $allowed = false;
        expect($shown['renewal_refusal'])->toBe($refusal->getMessage());
    }

    expect($shown['can_renew'])->toBe($allowed)->toBeFalse();
})->with('refused renewals');

test('the can_renew flag is true exactly when the action allows it, for a renewable loan', function () {
    $loan = renewableLoan();

    $shown = flagShownFor($loan);

    expect($shown)->toBe(['can_renew' => true, 'renewal_refusal' => null]);

    app(RenewLoan::class)->handle($loan, $loan->user);

    // And once the action has used the renewal up, the page says so too.
    expect(flagShownFor($loan)['can_renew'])->toBeFalse();
});

test('the flag follows RenewLoan, not a rule of its own: break a rule there and the flag changes with it', function () {
    $loan = renewableLoan();

    expect(flagShownFor($loan)['can_renew'])->toBeTrue();

    // The same action with one rule broken: it now believes someone is
    // waiting for every book. Nothing in the loans page was touched.
    app()->bind(RenewLoan::class, fn () => new class(app(CalculateLateFine::class)) extends RenewLoan
    {
        protected function isWantedByAnotherMember(Loan $loan): bool
        {
            return true;
        }
    });

    $shown = flagShownFor($loan);

    expect($shown['can_renew'])->toBeFalse()
        ->and($shown['renewal_refusal'])->toBe('This book cannot be renewed because someone else is waiting for it.');

    expect(fn () => app(RenewLoan::class)->handle($loan, $loan->user))->toThrow(RenewalBookIsWanted::class);
});

test('the flag also turns true when the action’s rule is relaxed, even for a loan the old display-only limit would refuse', function () {
    $loan = renewableLoan();
    $loan->update(['renewals' => 1]);

    expect(flagShownFor($loan)['can_renew'])->toBeFalse();

    config(['library.max_renewals' => 2]);

    expect(flagShownFor($loan)['can_renew'])->toBeTrue();

    app(RenewLoan::class)->handle($loan, $loan->user);

    expect($loan->fresh()->renewals)->toBe(2)
        ->and(flagShownFor($loan)['can_renew'])->toBeFalse();
});

test('LoanResource holds no renewal limit of its own', function () {
    $source = file_get_contents(app_path('Http/Resources/LoanResource.php'));

    expect($source)->not->toContain('RENEWAL_LIMIT')
        ->and($source)->not->toContain('max_renewals')
        ->and($source)->toContain('refusalFor');
});
