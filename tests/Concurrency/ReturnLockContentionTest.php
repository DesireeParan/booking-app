<?php

/*
|--------------------------------------------------------------------------
| Returns, with two real PostgreSQL connections
|--------------------------------------------------------------------------
|
| Same method as BorrowLockContentionTest. The first desk returns a loan
| inside a transaction the test keeps open, so its locks and writes are held.
| A second desk, in a separate PHP process with its own connection, then
| returns something that overlaps. The test checks, in pg_stat_activity, that
| the second desk is blocked on a lock, then commits the first, and checks
| the second desk acted on what the first one left behind.
|
| What they prove: the copy lock in ReturnBook makes a second return of the
| same loan wait and then be refused, so one return means one fine; and the
| conditional claim on a reservation stops two copies of one book promoting
| the same member.
|
| What they do not prove: that nothing else is wrong under load. They check
| one deterministic interleaving each, not every possible one, and nothing
| about deadlocks. See docs/testing.md.
|
*/

use App\Actions\ReturnBook;
use App\Enums\CopyStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\LoanAlreadyReturned;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    // These tests commit for real, so leave nothing behind for later tests.
    DB::statement('TRUNCATE TABLE users, categories, authors RESTART IDENTITY CASCADE');
});

test('two simultaneous returns of the same loan: the second waits on the copy lock, is refused, and only one fine exists', function () {
    $staff = User::factory()->librarian()->create();
    $copy = BookCopy::factory()->onLoan()->create();
    $loan = Loan::factory()->for($copy, 'bookCopy')->create([
        'borrowed_at' => now()->subDays(30),
        'due_at' => now()->subDays(5)->subMinute(),
    ]);

    $result = returnWhileSecondDeskWaits($loan, $loan, $staff, expectedBlockedOn: ['for update', 'book_copies']);

    expect($result)->toBe(['outcome' => 'refused', 'exception' => LoanAlreadyReturned::class])
        ->and(Fine::query()->where('loan_id', $loan->id)->count())->toBe(1)
        ->and($loan->fresh()->returned_at)->not->toBeNull()
        ->and($copy->fresh()->status)->toBe(CopyStatus::Available);
});

test('two copies of one book returned at once promote two different members, not the same one twice', function () {
    $staff = User::factory()->librarian()->create();
    $book = Book::factory()->create();
    $firstLoan = Loan::factory()->for(BookCopy::factory()->onLoan()->create(['book_id' => $book->id]), 'bookCopy')->active()->create();
    $secondLoan = Loan::factory()->for(BookCopy::factory()->onLoan()->create(['book_id' => $book->id]), 'bookCopy')->active()->create();
    [$firstInLine, $secondInLine] = Reservation::factory()->waiting()->count(2)->create(['book_id' => $book->id]);

    // Different copies, so the copy lock does not make the second desk wait.
    // It reaches the reservation the first desk has just claimed, and waits there.
    $result = returnWhileSecondDeskWaits($firstLoan, $secondLoan, $staff, expectedBlockedOn: ['update', 'reservations']);

    expect($result)->toBe(['outcome' => 'returned'])
        ->and($firstInLine->fresh()->copy_id)->toBe($firstLoan->book_copy_id)
        ->and($secondInLine->fresh()->status)->toBe(ReservationStatus::Ready)
        ->and($secondInLine->fresh()->copy_id)->toBe($secondLoan->book_copy_id)
        ->and($firstLoan->bookCopy->fresh()->status)->toBe(CopyStatus::OnHold)
        ->and($secondLoan->bookCopy->fresh()->status)->toBe(CopyStatus::OnHold);
});

/**
 * Return the first loan in a transaction that stays open, start a second desk
 * returning the other loan in a separate process, prove it is blocked on the
 * expected statement, then commit.
 *
 * @param  array<int, string>  $expectedBlockedOn  Fragments the blocked statement must contain.
 * @return array<string, string> The second desk's own report of what happened.
 */
function returnWhileSecondDeskWaits(Loan $firstLoan, Loan $secondLoan, User $staff, array $expectedBlockedOn): array
{
    $process = null;
    $pipes = [];

    try {
        DB::beginTransaction();

        // The real action. Its locks and writes are held until we commit.
        app(ReturnBook::class)->handle($firstLoan, $staff);

        $process = startReturnWorker($secondLoan, $staff, $pipes);

        $blockedStatement = waitForBlockedReturnWorker($process, $pipes);

        foreach ($expectedBlockedOn as $fragment) {
            expect($blockedStatement)->toContain($fragment);
        }

        DB::commit();

        return finishReturnWorker($process, $pipes);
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
 * Start tests/Concurrency/return-worker.php with the same database settings
 * as this process.
 *
 * @param  array<int, resource>  $pipes
 * @return resource
 */
function startReturnWorker(Loan $loan, User $staff, array &$pipes)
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
        [PHP_BINARY, __DIR__.'/return-worker.php', (string) $loan->id, (string) $staff->id],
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
function waitForBlockedReturnWorker($process, array $pipes): string
{
    $deadline = microtime(true) + 30;

    while (microtime(true) < $deadline) {
        // pg_stat_activity is a per-transaction snapshot; see BorrowLockContentionTest.
        DB::select('select pg_stat_clear_snapshot()');

        $row = DB::selectOne(
            "select query from pg_stat_activity where application_name = 'return-worker' and wait_event_type = 'Lock'"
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

    test()->fail('The second desk never blocked on a lock. Still running: '.var_export($running, true).". Its output: {$output}");
}

/**
 * Wait for the worker to exit and decode its report.
 *
 * @param  resource  $process
 * @param  array<int, resource>  $pipes
 * @return array<string, string>
 */
function finishReturnWorker($process, array $pipes): array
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
