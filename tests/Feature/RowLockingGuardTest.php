<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Log;

/*
|--------------------------------------------------------------------------
| The row-locking boot guard
|--------------------------------------------------------------------------
|
| SQLite compiles "select ... for update" to nothing at all, so on SQLite
| every lock in App\Actions is a silent no-op and the application goes on
| looking healthy while two desks hand out the same copy. The guard in
| AppServiceProvider turns that invisible correctness failure into a visible
| startup failure.
|
| It is deliberately asymmetric: production refuses to boot, everywhere else
| warns. These tests pin both halves, because the asymmetry is the decision —
| a guard that threw everywhere would stop a fresh clone running
| key:generate, and one that only ever warned would scroll past unread in the
| place it matters most.
|
| See docs/decisions/017-refuse-to-boot-without-row-locking.md.
*/

/**
 * Run the guard against one driver name, in one environment.
 *
 * The guard runs during boot, which has already happened by the time a test
 * body runs, so it is invoked directly. It takes the driver as an argument,
 * so nothing here has to repoint the default database connection — doing so
 * would leave RefreshDatabase trying to roll back a transaction on a
 * connection that no longer exists.
 */
function runRowLockingGuard(string $driver, string $environment = 'local'): void
{
    app()->detectEnvironment(fn (): string => $environment);

    (new ReflectionClass(AppServiceProvider::class))
        ->getMethod('guardAgainstDriversWithoutRowLocking')
        ->invoke(new AppServiceProvider(app()), $driver);
}

describe('in production', function () {
    it('refuses to boot on SQLite, which discards locks silently', function () {
        expect(fn () => runRowLockingGuard('sqlite', 'production'))
            ->toThrow(RuntimeException::class, 'does not support SELECT ... FOR UPDATE');
    });

    it('names the driver and points at .env.example so the fix is obvious', function () {
        expect(fn () => runRowLockingGuard('sqlite', 'production'))
            ->toThrow(RuntimeException::class, '[sqlite]')
            ->and(fn () => runRowLockingGuard('sqlite', 'production'))
            ->toThrow(RuntimeException::class, '.env.example');
    });

    it('boots on PostgreSQL, the driver the application runs on', function () {
        runRowLockingGuard('pgsql', 'production');
    })->throwsNoExceptions();

    /*
    | The guard asks whether locks work, not whether the driver is the one
    | this application happens to use. Postgres is required for other reasons
    | (ILIKE, JSON operators) but those are not this guard's business, and a
    | guard that refused MySQL would be making a claim it cannot support.
    */
    it('allows every other driver whose grammar emits a real lock', function (string $driver) {
        runRowLockingGuard($driver, 'production');
    })->with(['mysql', 'mariadb', 'sqlsrv'])->throwsNoExceptions();
});

describe('outside production', function () {
    it('warns instead of throwing, so a fresh clone can still run artisan', function () {
        Log::spy();

        runRowLockingGuard('sqlite', 'local');

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'silent no-op'))
            ->once();
    });

    it('says nothing at all when the driver does support locking', function () {
        Log::spy();

        runRowLockingGuard('pgsql', 'local');

        Log::shouldNotHaveReceived('warning');
    });
});
