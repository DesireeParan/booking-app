<?php

/*
|--------------------------------------------------------------------------
| A reservation, in its own process
|--------------------------------------------------------------------------
|
| Run by the concurrency tests as: php reserve-worker.php <book id> <member id>
|
| It boots the application, opens its own database connection and calls
| ReserveBook exactly as the book page does. If another transaction holds the
| lock this call needs, it blocks here, in this process, while the test
| carries on in its own. It prints one line of JSON describing the outcome.
|
*/

use App\Actions\ReserveBook;
use App\Exceptions\ReservationRefused;
use App\Models\Book;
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
config(["database.connections.{$connection}.application_name" => 'reserve-worker']);

[, $bookId, $memberId] = $argv;

try {
    $reservation = app(ReserveBook::class)->handle(
        User::query()->findOrFail($memberId),
        Book::query()->findOrFail($bookId),
    );

    echo json_encode(['outcome' => 'reserved', 'id' => (string) $reservation->getKey()]);
} catch (ReservationRefused $refusal) {
    echo json_encode(['outcome' => 'refused', 'exception' => $refusal::class]);
}
