<?php

/*
|--------------------------------------------------------------------------
| Reservations, with two real PostgreSQL connections
|--------------------------------------------------------------------------
|
| Same method as the other tests in this directory. The test holds a
| transaction open, so its locks and writes are held. A reservation runs in a
| separate PHP process with its own connection. The test checks, in
| pg_stat_activity, that the reservation is blocked on the book's copy locks,
| then commits, and checks the reservation acted on what the first transaction
| left behind.
|
| What these prove about ReserveBook: it locks the book's copies before it
| checks anything, so a reservation that overlaps a return, another
| reservation, or a renewal waits for it and then decides on the committed
| result. The renewal side of that race is in RenewLockContentionTest, where
| both actions are real.
|
| What they do NOT prove: nothing here tests the hold expiring, because
| nothing expires holds yet. See docs/testing.md.
|
*/

use App\Actions\ReserveBook;
use App\Actions\ReturnBook;
use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\AlreadyReservedThisBook;
use App\Exceptions\CopyAvailableToBorrow;
use App\Models\Book;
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
 * A book whose only copy is out on loan, committed for real: there is a real
 * queue to join, so ReserveBook has no reason of its own to refuse.
 *
 * @return array{0: Book, 1: Loan}
 */
function committedReservableBook(): array
{
    $copy = BookCopy::factory()->onLoan()->create();

    $loan = Loan::factory()
        ->for(User::factory()->create())
        ->for($copy, 'bookCopy')
        ->active()
        ->create();

    return [$copy->book, $loan];
}

test('a reservation arriving while the only copy is being returned: it waits for the copy lock, then finds the copy on the shelf and says to borrow it', function () {
    [$book, $loan] = committedReservableBook();
    $member = User::factory()->create();
    $librarian = User::factory()->librarian()->create();

    // The scenario is only real if nobody is queueing: with a queue, the
    // return would promote somebody and leave the copy on hold instead.
    expect(Reservation::query()->where('book_id', $book->getKey())->exists())->toBeFalse()
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::OnLoan);

    $result = reserveWhileAnotherTransactionHolds($book, $member, expectBlocked: true, holding: function () use ($loan, $librarian): void {
        app(ReturnBook::class)->handle($loan, $librarian);
    });

    // The copy went back on the shelf while the reservation waited, so by the
    // time it ran there was nothing to queue for.
    expect($result)->toBe(['outcome' => 'refused', 'exception' => CopyAvailableToBorrow::class])
        ->and($loan->bookCopy->fresh()->status)->toBe(CopyStatus::Available)
        ->and(Reservation::query()->where('book_id', $book->getKey())->count())->toBe(0);
});

test('two members reserving the same book at once: the second waits, and they get distinct queue places', function () {
    [$book] = committedReservableBook();
    $first = User::factory()->create();
    $second = User::factory()->create();

    $result = reserveWhileAnotherTransactionHolds($book, $second, expectBlocked: true, holding: function () use ($first, $book): void {
        app(ReserveBook::class)->handle($first, $book);
    });

    expect($result['outcome'])->toBe('reserved');

    $positions = Reservation::query()
        ->withQueuePosition()
        ->where('book_id', $book->getKey())
        ->orderBy('id')
        ->get();

    // Both reservations exist, both are waiting, and neither was given the
    // other's place: the second saw the first's committed row before it
    // inserted its own.
    expect($positions)->toHaveCount(2)
        ->and($positions->pluck('status')->all())->toBe([ReservationStatus::Waiting, ReservationStatus::Waiting])
        ->and($positions->pluck('queue_position')->map(fn ($position): int => (int) $position)->all())->toBe([1, 2])
        ->and($positions->pluck('user_id')->all())->toBe([$first->getKey(), $second->getKey()]);
});

test('the same member reserving the same book twice at once: the second waits and is refused, leaving one reservation', function () {
    [$book] = committedReservableBook();
    $member = User::factory()->create();

    $result = reserveWhileAnotherTransactionHolds($book, $member, expectBlocked: true, holding: function () use ($member, $book): void {
        app(ReserveBook::class)->handle($member, $book);
    });

    expect($result)->toBe(['outcome' => 'refused', 'exception' => AlreadyReservedThisBook::class])
        ->and(Reservation::query()->where('book_id', $book->getKey())->count())->toBe(1);
});

/**
 * Run $holding inside a transaction that stays open, start a reservation of
 * the book in a separate process, prove it is blocked on the book's copy
 * locks, then commit so it can carry on.
 *
 * @param  callable(): void  $holding
 * @return array<string, string> The reservation's own report of what happened.
 */
function reserveWhileAnotherTransactionHolds(Book $book, User $member, bool $expectBlocked, callable $holding): array
{
    $process = null;
    $pipes = [];

    try {
        DB::beginTransaction();

        $holding();

        $process = startReserveWorker($book, $member, $pipes);

        if ($expectBlocked) {
            $blockedStatement = waitForBlockedReserveWorker($process, $pipes);

            expect($blockedStatement)->toContain('for update')->toContain('book_copies');

            DB::commit();

            return finishReserveWorker($process, $pipes);
        }

        $report = finishReserveWorker($process, $pipes);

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
 * Start tests/Concurrency/reserve-worker.php with the same database settings
 * as this process.
 *
 * @param  array<int, resource>  $pipes
 * @return resource
 */
function startReserveWorker(Book $book, User $member, array &$pipes)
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
        [PHP_BINARY, __DIR__.'/reserve-worker.php', (string) $book->getKey(), (string) $member->getKey()],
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
function waitForBlockedReserveWorker($process, array $pipes): string
{
    $deadline = microtime(true) + 30;

    while (microtime(true) < $deadline) {
        // pg_stat_activity is a per-transaction snapshot; see BorrowLockContentionTest.
        DB::select('select pg_stat_clear_snapshot()');

        $row = DB::selectOne(
            "select query from pg_stat_activity where application_name = 'reserve-worker' and wait_event_type = 'Lock'"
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

    test()->fail('The reservation never blocked on a lock. Still running: '.var_export($running, true).". Its output: {$output}");
}

/**
 * Wait for the worker to exit and decode its report.
 *
 * @param  resource  $process
 * @param  array<int, resource>  $pipes
 * @return array<string, string>
 */
function finishReserveWorker($process, array $pipes): array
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
