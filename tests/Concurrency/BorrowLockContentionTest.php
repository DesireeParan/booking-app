<?php

/*
|--------------------------------------------------------------------------
| Row locks, with two real PostgreSQL connections
|--------------------------------------------------------------------------
|
| What these tests do: the first desk lends inside a transaction that the test
| keeps open, so its row locks are held. A second desk, in a separate PHP
| process with its own connection, then tries to lend the same copy (or lend
| to the same member). The test checks, in pg_stat_activity, that the second
| desk is blocked on a FOR UPDATE, then commits the first, and checks the
| second desk was refused on the state the first one left behind.
|
| What they prove: the lockForUpdate() calls in BorrowBook make a concurrent
| transaction wait, and the waiter re-reads committed data afterwards. Delete
| the copy lock or the member lock and the matching test fails.
|
| What they do not prove: that nothing else is wrong under load. They check
| one deterministic interleaving, not every possible one. See docs/testing.md.
|
*/

use App\Actions\BorrowBook;
use App\Enums\CopyStatus;
use App\Exceptions\BorrowLimitReached;
use App\Exceptions\CopyNotAvailable;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    // These tests commit for real, so leave nothing behind for later tests.
    DB::statement('TRUNCATE TABLE users, categories, authors RESTART IDENTITY CASCADE');
});

test('a second desk waits on the copy lock, then is refused because the copy went on loan', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    $result = lendWhileSecondDeskWaits($first, $copy, $second, $copy, lockedTable: 'book_copies');

    expect($result)->toBe(['outcome' => 'refused', 'exception' => CopyNotAvailable::class])
        ->and(Loan::query()->where('book_copy_id', $copy->id)->pluck('user_id')->all())->toBe([$first->id])
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
});

test('a second desk waits on the member lock, then is refused because the member reached the limit', function () {
    $member = User::factory()->create();
    Loan::factory()->for($member)->active()->count(2)->create();
    $firstCopy = BookCopy::factory()->available()->create();
    $secondCopy = BookCopy::factory()->available()->create();

    // Two different copies, one member: only the member lock can stop both.
    $result = lendWhileSecondDeskWaits($member, $firstCopy, $member, $secondCopy, lockedTable: 'users');

    expect($result)->toBe(['outcome' => 'refused', 'exception' => BorrowLimitReached::class])
        ->and($member->loans()->whereNull('returned_at')->count())->toBe(3)
        ->and($secondCopy->fresh()->status)->toBe(CopyStatus::Available);
});

/**
 * Lend the first copy in a transaction that stays open, start a second desk
 * on the other pair in a separate process, prove it is blocked, then commit.
 *
 * @return array<string, string> The second desk's own report of what happened.
 */
function lendWhileSecondDeskWaits(User $firstMember, BookCopy $firstCopy, User $secondMember, BookCopy $secondCopy, string $lockedTable): array
{
    $process = null;
    $pipes = [];

    try {
        DB::beginTransaction();

        // The real action. Its locks and writes are held until we commit.
        app(BorrowBook::class)->handle($firstMember, $firstCopy);

        $process = startBorrowWorker($secondMember, $secondCopy, $pipes);

        $blockedStatement = waitForBlockedWorker($process, $pipes);

        expect($blockedStatement)->toContain('for update')->toContain($lockedTable);

        DB::commit();

        return finishBorrowWorker($process, $pipes);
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
 * Start tests/Concurrency/borrow-worker.php with the same database settings
 * as this process.
 *
 * @param  array<int, resource>  $pipes
 * @return resource
 */
function startBorrowWorker(User $member, BookCopy $copy, array &$pipes)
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
        [PHP_BINARY, __DIR__.'/borrow-worker.php', (string) $member->id, (string) $copy->id],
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
function waitForBlockedWorker($process, array $pipes): string
{
    $deadline = microtime(true) + 30;

    while (microtime(true) < $deadline) {
        // pg_stat_activity is a per-transaction snapshot. This connection is
        // inside the open transaction, so without this it would keep showing
        // the moment the transaction began, before the worker existed.
        DB::select('select pg_stat_clear_snapshot()');

        $row = DB::selectOne(
            "select query from pg_stat_activity where application_name = 'borrow-worker' and wait_event_type = 'Lock'"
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
function finishBorrowWorker($process, array $pipes): array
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
