<?php

/*
|--------------------------------------------------------------------------
| The ready-to-collect claim, with two real PostgreSQL connections
|--------------------------------------------------------------------------
|
| Same method as the other contention tests. This process claims a promotion
| inside a transaction it keeps open, so the row lock its UPDATE takes is
| held. A second worker, in a separate PHP process with its own connection,
| then runs the same listener for the same reservation. The test checks, in
| pg_stat_activity, that the second worker is genuinely blocked on that lock,
| commits the first, and then checks what the second one did once it was let
| through.
|
| What they prove: the conditional UPDATE in NotifyMemberOfReadyHold really is
| arbitrated by the database rather than by luck, so two workers racing one
| promotion send exactly one notification; and the losing worker is the one
| that sends nothing, rather than both sending or neither.
|
| This is the claim the feature tests could only argue. A single-process test
| can show that a second call in sequence sends nothing; only two connections
| can show that a second call *at the same moment* does, because the thing
| being relied on is row-level locking inside one statement.
|
| What they do not prove: that nothing else is wrong under load. They check
| one deterministic interleaving each, not every possible one, and nothing
| about deadlocks. See docs/testing.md.
|
*/

use App\Enums\ReservationStatus;
use App\Events\ReservationReady;
use App\Listeners\NotifyMemberOfReadyHold;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\ReservationReadyNotification;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    // The send must not leave this process, and must happen inline so that
    // what lands in `notifications` is a true count of what was sent.
    config(['mail.default' => 'array', 'queue.default' => 'sync']);
});

afterEach(function (): void {
    // These tests commit for real, so leave nothing behind for later tests.
    DB::statement('TRUNCATE TABLE users, categories, authors RESTART IDENTITY CASCADE');
});

test('two workers racing the same promotion: the second waits on the row lock and sends nothing', function () {
    $member = User::factory()->create();
    $reservation = readyHoldFor($member);

    // The scenario is real before the race: a hold being kept for this
    // member, nobody told yet.
    expect($reservation->status)->toBe(ReservationStatus::Ready)
        ->and($reservation->notified_at)->toBeNull()
        ->and($member->notifications()->count())->toBe(0);

    $result = notifyWhileSecondWorkerWaits($reservation);

    // The second worker was let through, found the claim taken, and sent
    // nothing.
    expect($result)->toBe(['outcome' => 'skipped', 'sends' => 0]);

    // Exactly one notification exists for this member, from the winner.
    expect($member->notifications()->count())->toBe(1)
        ->and($member->notifications()->sole()->type)
        ->toBe(ReservationReadyNotification::class);

    // And the claim records that it happened, once.
    expect($reservation->fresh()->notified_at)->not->toBeNull()
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Ready);
});

test('the losing worker still loses when it is the one that gets there first', function () {
    // The mirror of the test above: this process is the one that arrives
    // second. It proves the outcome is decided by who commits first, not by
    // which process happens to be the test.
    $member = User::factory()->create();
    $reservation = readyHoldFor($member);

    expect($reservation->notified_at)->toBeNull();

    $pipes = [];
    $process = null;

    try {
        // The other worker goes first, on its own connection, and finishes.
        $process = startNotifyWorker($reservation, $pipes);
        $firstResult = finishNotifyWorker($process, $pipes);

        expect($firstResult['outcome'])->toBe('sent');

        // Now this process tries the same promotion. The claim is already
        // taken and committed, so it must send nothing.
        app(NotifyMemberOfReadyHold::class)->handle(new ReservationReady($reservation->fresh()));

        expect($member->notifications()->count())->toBe(1);
    } finally {
        if (is_resource($process)) {
            proc_close($process);
        }
    }
});

test('a promotion released after a failed send can be claimed again, once', function () {
    // The two mechanisms together: the claim is released (as it is when a
    // send fails for good), and two workers then race the retry. Exactly one
    // of them must send.
    $member = User::factory()->create();
    $reservation = readyHoldFor($member);

    // A claim that was taken and then handed back, which is the state
    // ReservationReadyNotification::failed() leaves behind.
    $reservation->forceFill(['notified_at' => now()->subMinutes(5)])->save();
    DB::table('reservations')->where('id', $reservation->getKey())->update(['notified_at' => null]);

    expect($reservation->fresh()->notified_at)->toBeNull()
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Ready);

    $result = notifyWhileSecondWorkerWaits($reservation);

    expect($result)->toBe(['outcome' => 'skipped', 'sends' => 0])
        ->and($member->notifications()->count())->toBe(1)
        ->and($reservation->fresh()->notified_at)->not->toBeNull();
});

/**
 * A reservation that is ready, with a copy set aside, and nobody told yet.
 */
function readyHoldFor(User $member): Reservation
{
    $book = Book::factory()->create();
    $copy = BookCopy::factory()->onHold()->create(['book_id' => $book->getKey()]);

    $reservation = Reservation::factory()->for($member)->holding($copy)->create();

    // holding() marks it as already notified; this test is about the moment
    // before that, so clear it without going through the model's guard.
    DB::table('reservations')->where('id', $reservation->getKey())->update(['notified_at' => null]);

    return $reservation->fresh();
}

/**
 * Run the listener in a transaction that stays open, start a second worker on
 * the same reservation in a separate process, prove it is blocked on the
 * claiming UPDATE, then commit.
 *
 * @return array<string, mixed> The second worker's own report of what happened.
 */
function notifyWhileSecondWorkerWaits(Reservation $reservation): array
{
    $process = null;
    $pipes = [];

    try {
        DB::beginTransaction();

        // The real listener. Its claiming UPDATE holds the row lock until we
        // commit, which is exactly what the second worker must run into.
        app(NotifyMemberOfReadyHold::class)->handle(new ReservationReady($reservation->fresh()));

        // The winner really did claim and send, inside this transaction.
        expect(DB::table('reservations')->where('id', $reservation->getKey())->value('notified_at'))
            ->not->toBeNull();

        $process = startNotifyWorker($reservation, $pipes);

        $blockedStatement = waitForBlockedNotifyWorker($process, $pipes);

        // It is blocked on the claim itself, not on something incidental.
        expect($blockedStatement)->toContain('update')
            ->and($blockedStatement)->toContain('reservations')
            ->and($blockedStatement)->toContain('notified_at');

        DB::commit();

        return finishNotifyWorker($process, $pipes);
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
 * Start tests/Concurrency/notify-worker.php with the same database settings
 * as this process.
 *
 * @param  array<int, resource>  $pipes
 * @return resource
 */
function startNotifyWorker(Reservation $reservation, array &$pipes)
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
        [PHP_BINARY, __DIR__.'/notify-worker.php', (string) $reservation->getKey()],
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
function waitForBlockedNotifyWorker($process, array $pipes): string
{
    $deadline = microtime(true) + 30;

    while (microtime(true) < $deadline) {
        // pg_stat_activity is a per-transaction snapshot; see BorrowLockContentionTest.
        DB::select('select pg_stat_clear_snapshot()');

        $row = DB::selectOne(
            "select query from pg_stat_activity where application_name = 'notify-worker' and wait_event_type = 'Lock'"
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

    test()->fail('The second worker never blocked on a lock. Still running: '.var_export($running, true).". Its output: {$output}");
}

/**
 * Wait for the worker to exit and decode its report.
 *
 * @param  resource  $process
 * @param  array<int, resource>  $pipes
 * @return array<string, mixed>
 */
function finishNotifyWorker($process, array $pipes): array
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
