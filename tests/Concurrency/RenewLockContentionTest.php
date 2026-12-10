<?php

/*
|--------------------------------------------------------------------------
| Renewals, with two real PostgreSQL connections
|--------------------------------------------------------------------------
|
| Same method as BorrowLockContentionTest and ReturnLockContentionTest. The
| test holds a transaction open, so its locks and writes are held. A renewal
| runs in a separate PHP process with its own connection. The test checks, in
| pg_stat_activity, that the renewal is blocked on the copy's row lock, then
| commits, and checks the renewal acted on what the first transaction left
| behind.
|
| What they prove about RenewLoan: it takes the copy lock first and re-reads
| everything after getting it, so a renewal that overlaps another renewal, a
| return, or a reservation, waits for it and then decides on the committed
| result.
|
| Both sides of the renewal/reservation race are now real application code.
| The reserving side is App\Actions\ReserveBook, running in this process
| inside a transaction the test holds open; the renewing side is
| App\Actions\RenewLoan, running in a separate process against its own
| connection. Neither is played by hand, so these tests show the two actions
| as shipped cannot both succeed. The control test at the end still plays a
| reservation by hand, deliberately skipping the copy lock, to show the
| outcome ReserveBook's lock exists to prevent. See docs/testing.md.
|
*/

use App\Actions\RenewLoan;
use App\Actions\ReserveBook;
use App\Actions\ReturnBook;
use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\RenewalBookIsWanted;
use App\Exceptions\RenewalLimitReached;
use App\Exceptions\RenewalLoanReturned;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    // These tests commit for real, so leave nothing behind for later tests.
    DB::statement('TRUNCATE TABLE users, categories, authors RESTART IDENTITY CASCADE');
});

/**
 * A loan every renewal rule is happy with, committed for real.
 */
function committedRenewableLoan(): Loan
{
    return Loan::factory()
        ->for(User::factory()->create())
        ->for(BookCopy::factory()->onLoan()->create(), 'bookCopy')
        ->active()
        ->create();
}

test('the real ReserveBook and the real RenewLoan arriving together: the renewal waits for ReserveBook’s copy lock, then sees the queue and is refused', function () {
    $loan = committedRenewableLoan();
    $originalDueAt = $loan->due_at->copy();
    $member = User::factory()->create();
    $book = $loan->bookCopy->book;

    // The scenario has to be real before the outcome means anything: the only
    // copy must be out, or ReserveBook would refuse for its own reasons and
    // the renewal would never meet a queue at all.
    expect($book->copies()->where('status', CopyStatus::Available)->exists())->toBeFalse()
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::OnLoan)
        ->and(app(RenewLoan::class)->refusalFor($loan->fresh(), $loan->user))->toBeNull();

    $reservation = null;

    // Both sides are the shipped actions. ReserveBook runs here, inside a
    // transaction the helper holds open; RenewLoan runs in its own process.
    $result = renewWhileAnotherTransactionHolds($loan, expectBlocked: true, holding: function () use ($member, $book, &$reservation): void {
        $reservation = app(ReserveBook::class)->handle($member, $book);
    });

    // The renewal lost: the reservation stands and the loan did not move.
    expect($result)->toBe(['outcome' => 'refused', 'exception' => RenewalBookIsWanted::class])
        ->and($loan->fresh()->renewals)->toBe(0)
        ->and($loan->fresh()->due_at->equalTo($originalDueAt))->toBeTrue()
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Waiting);

    // Exactly one of the two happened, which is the whole point.
    expect(Reservation::query()->where('book_id', $book->getKey())->count())->toBe(1);
});

test('the renewal arriving first wins instead, and the reservation that follows is still consistent: never both, never neither', function () {
    $loan = committedRenewableLoan();
    $originalDueAt = $loan->due_at->copy();
    $member = User::factory()->create();
    $book = $loan->bookCopy->book;

    expect(app(RenewLoan::class)->refusalFor($loan->fresh(), $loan->user))->toBeNull();

    // This time the renewal commits first, in this process. ReserveBook then
    // runs against the renewed loan and is unaffected: a renewal does not
    // close the queue, it only means this copy comes back later.
    app(RenewLoan::class)->handle($loan, $loan->user);

    expect($loan->fresh()->renewals)->toBe(1)
        ->and($loan->fresh()->due_at->equalTo($originalDueAt->copy()->addDays(7)))->toBeTrue();

    $reservation = app(ReserveBook::class)->handle($member, $book);

    expect($reservation->status)->toBe(ReservationStatus::Waiting);

    // And the loan cannot be renewed again, so the member who queued is not
    // kept waiting indefinitely. With max_renewals of 1 the limit rule is the
    // one that speaks first; raising the limit shows the queue refusing it
    // too, which is the rule this race is about.
    expect(app(RenewLoan::class)->refusalFor($loan->fresh(), $loan->user))
        ->toBeInstanceOf(RenewalLimitReached::class);

    config(['library.max_renewals' => 2]);

    expect(app(RenewLoan::class)->refusalFor($loan->fresh(), $loan->user))
        ->toBeInstanceOf(RenewalBookIsWanted::class);
});

test('two renewals of the same loan at once: the second waits, is refused, and the due date moves once', function () {
    $loan = committedRenewableLoan();
    $originalDueAt = $loan->due_at->copy();

    $result = renewWhileAnotherTransactionHolds($loan, expectBlocked: true, holding: function () use ($loan): void {
        app(RenewLoan::class)->handle($loan, $loan->user);
    });

    expect($result)->toBe(['outcome' => 'refused', 'exception' => RenewalLimitReached::class])
        ->and($loan->fresh()->renewals)->toBe(1)
        ->and($loan->fresh()->due_at->equalTo($originalDueAt->copy()->addDays(7)))->toBeTrue();
});

test('a renewal arriving while the loan is being returned: it waits, then finds the loan returned and is refused', function () {
    $loan = committedRenewableLoan();
    $librarian = User::factory()->librarian()->create();
    $originalDueAt = $loan->due_at->copy();

    $result = renewWhileAnotherTransactionHolds($loan, expectBlocked: true, holding: function () use ($loan, $librarian): void {
        app(ReturnBook::class)->handle($loan, $librarian);
    });

    expect($result)->toBe(['outcome' => 'refused', 'exception' => RenewalLoanReturned::class])
        ->and($loan->fresh()->returned_at)->not->toBeNull()
        ->and($loan->fresh()->renewals)->toBe(0)
        ->and($loan->fresh()->due_at->equalTo($originalDueAt))->toBeTrue();
});

test('control: a reservation that queues WITHOUT taking the copy lock is invisible to a renewal running at the same moment', function () {
    $loan = committedRenewableLoan();

    // This is the outcome the first test exists to rule out, shown happening
    // when the reserving side skips the lock. The renewal does not wait,
    // finds nobody queued (the reservation is not committed yet), renews, and
    // the reservation then commits against an already-renewed loan: both
    // succeeded, and a member is queueing for a book that has just been kept
    // for another two weeks. ReserveBook takes the lock precisely so this
    // cannot happen; this is what it would look like if that lock were ever
    // removed, and it is why the lock is the first thing that action does.
    $result = renewWhileAnotherTransactionHolds($loan, expectBlocked: false, holding: function () use ($loan): void {
        Reservation::factory()->waiting()->create(['book_id' => $loan->bookCopy->book_id]);
    });

    expect($result)->toBe(['outcome' => 'renewed'])
        ->and($loan->fresh()->renewals)->toBe(1)
        ->and(Reservation::query()->where('book_id', $loan->bookCopy->book_id)->count())->toBe(1);
});

/**
 * Run $holding inside a transaction that stays open, start a renewal of the
 * loan in a separate process, and then either prove the renewal is blocked on
 * the copy's row lock (and commit so it can carry on) or, for the control,
 * let it finish while the transaction is still open.
 *
 * @param  callable(): void  $holding
 * @return array<string, string> The renewal's own report of what happened.
 */
function renewWhileAnotherTransactionHolds(Loan $loan, bool $expectBlocked, callable $holding): array
{
    $process = null;
    $pipes = [];

    try {
        DB::beginTransaction();

        $holding();

        $process = startRenewWorker($loan, $pipes);

        if ($expectBlocked) {
            $blockedStatement = waitForBlockedRenewWorker($process, $pipes);

            expect($blockedStatement)->toContain('for update')->toContain('book_copies');

            DB::commit();

            return finishRenewWorker($process, $pipes);
        }

        $report = finishRenewWorker($process, $pipes);

        DB::commit();

        return $report;
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
}

/**
 * Start tests/Concurrency/renew-worker.php, as the loan's own member, with
 * the same database settings as this process.
 *
 * @param  array<int, resource>  $pipes
 * @return resource
 */
function startRenewWorker(Loan $loan, array &$pipes)
{
    $connection = config('database.default');
    $settings = config("database.connections.{$connection}");

    $environment = array_merge(getenv(), [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => $connection,
        'DB_HOST' => (string) $settings['host'],
        'DB_PORT' => (string) $settings['port'],
        'DB_DATABASE' => (string) $settings['database'],
        'DB_USERNAME' => (string) $settings['username'],
        'DB_PASSWORD' => (string) $settings['password'],
        'DB_URL' => '',
    ]);

    $process = proc_open(
        [PHP_BINARY, __DIR__.'/renew-worker.php', (string) $loan->id, (string) $loan->user_id],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        base_path(),
        $environment,
    );

    expect($process)->toBeResource();

    return $process;
}

/**
 * Wait until the worker's connection is blocked waiting for a lock, and
 * return the statement it is blocked on. Fails the test if it never blocks
 * or if it finishes without having waited.
 *
 * @param  resource  $process
 * @param  array<int, resource>  $pipes
 */
function waitForBlockedRenewWorker($process, array $pipes): string
{
    $deadline = microtime(true) + 30;

    while (microtime(true) < $deadline) {
        // pg_stat_activity is a per-transaction snapshot; see BorrowLockContentionTest.
        DB::select('select pg_stat_clear_snapshot()');

        $row = DB::selectOne(
            "select query from pg_stat_activity where application_name = 'renew-worker' and wait_event_type = 'Lock'"
        );

        if ($row !== null) {
            return strtolower($row->query);
        }

        if (! proc_get_status($process)['running']) {
            break;
        }

        usleep(100_000);
    }

    $running = proc_get_status($process)['running'];
    proc_terminate($process);
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

    test()->fail('The renewal never blocked on a lock. Still running: '.var_export($running, true).". Its output: {$output}");
}

/**
 * Wait for the worker to exit and decode its report.
 *
 * @param  resource  $process
 * @param  array<int, resource>  $pipes
 * @return array<string, string>
 */
function finishRenewWorker($process, array $pipes): array
{
    $deadline = microtime(true) + 30;

    while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
        usleep(50_000);
    }

    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);

    $report = json_decode((string) $output, true);

    expect($report)->toBeArray("The worker printed no report. Output: {$output} Errors: {$errors}");

    return $report;
}
