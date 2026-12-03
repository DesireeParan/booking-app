<?php

namespace App\Providers;

use App\Policies\PersonalAccessTokenPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Database drivers whose grammar actually emits a row lock.
     *
     * Laravel's SQLiteGrammar::compileLock() returns an empty string, so
     * SQLite is absent by fact rather than by preference. The list is of
     * drivers Laravel ships a real lock grammar for.
     *
     * @var list<string>
     */
    protected const DRIVERS_WITH_ROW_LOCKING = ['pgsql', 'mysql', 'mariadb', 'sqlsrv'];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->registerPolicies();
        $this->guardAgainstDriversWithoutRowLocking(
            (string) config('database.connections.'.config('database.default').'.driver'),
        );
    }

    /**
     * Refuse to serve production on a driver that silently discards row locks.
     *
     * Every circulation rule in App\Actions rests on lockForUpdate(): it is
     * what makes two desks returning the same loan take turns. SQLite's query
     * grammar compiles a lock to the empty string, so on SQLite the statement
     * runs, succeeds, and locks nothing. Nothing throws and nothing is logged
     * — the application looks healthy while two members are handed the same
     * copy.
     *
     * The failure is therefore invisible by construction, which is the whole
     * reason this check exists: it converts a silent correctness failure into
     * a loud startup failure.
     *
     * Production refuses to boot. Everywhere else only warns, because a fresh
     * clone has not configured a database yet and a developer running
     * `php artisan key:generate` should not be stopped by it. See
     * docs/decisions/017-refuse-to-boot-without-row-locking.md.
     *
     * @param  string  $driver  The default connection's driver, resolved by the
     *                          caller so this stays a decision about a driver
     *                          rather than a reader of global config.
     */
    protected function guardAgainstDriversWithoutRowLocking(string $driver): void
    {
        if (in_array($driver, self::DRIVERS_WITH_ROW_LOCKING, true)) {
            return;
        }

        $message = "Database driver [{$driver}] does not support SELECT ... FOR UPDATE. "
            .'Every lock in this application would be a silent no-op and concurrent '
            .'borrows, returns and reservations would corrupt each other. '
            .'Set DB_CONNECTION to a driver that supports row locking; see .env.example.';

        if (app()->isProduction()) {
            throw new RuntimeException($message);
        }

        Log::warning($message);
    }

    /**
     * Policies that cannot be discovered by name because the model is not in App\Models.
     */
    protected function registerPolicies(): void
    {
        Gate::policy(PersonalAccessToken::class, PersonalAccessTokenPolicy::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
