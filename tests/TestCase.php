<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Build the application, then make sure it is not pointed at a real database.
     *
     * The suite migrates from scratch and truncates tables, so it must never
     * run against a database that holds real data. A database whose name does
     * not end in "_test" stops the run before anything is touched, whatever
     * environment variable or .env value put it there.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $default = config('database.default');
        $database = (string) config("database.connections.{$default}.database");
        $url = config("database.connections.{$default}.url");

        $isDisposable = $default === 'sqlite'
            ? $database === ':memory:'
            : str_ends_with($database, '_test') && blank($url);

        if (! $isDisposable) {
            throw new LogicException(
                "Refusing to run the tests against connection [{$default}], database [{$database}]. "
                .'The test database name must end in "_test" and DB_URL must be empty. See docs/testing.md.'
            );
        }
    }
}
