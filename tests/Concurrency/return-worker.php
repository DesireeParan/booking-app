<?php

/*
|--------------------------------------------------------------------------
| Second desk, in its own process
|--------------------------------------------------------------------------
|
| Run by the concurrency tests as: php return-worker.php <loan id> <staff id>
|
| It boots the application, opens its own database connection and calls
| ReturnBook exactly as the return desk does. If another transaction holds
| the lock this call needs, it blocks here, in this process, while the test
| carries on in its own. It prints one line of JSON describing the outcome.
|
*/

use App\Actions\ReturnBook;
use App\Exceptions\ReturnRefused;
use App\Models\Loan;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.default');
$database = (string) config("database.connections.{$connection}.database");

// Same safety as Tests\TestCase: never touch a database that is not disposable.
if (! $app->environment('testing') || ! str_ends_with($database, '_test')) {
    fwrite(STDERR, "Refusing to run against [{$database}] outside the testing environment.\n");
    exit(2);
}

// A name the test can look up in pg_stat_activity to find this connection.
config(["database.connections.{$connection}.application_name" => 'return-worker']);

[, $loanId, $staffId] = $argv;

try {
    app(ReturnBook::class)->handle(
        Loan::query()->findOrFail($loanId),
        User::query()->findOrFail($staffId),
    );

    echo json_encode(['outcome' => 'returned']);
} catch (ReturnRefused $refusal) {
    echo json_encode(['outcome' => 'refused', 'exception' => $refusal::class]);
}
