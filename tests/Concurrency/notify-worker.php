<?php

/*
|--------------------------------------------------------------------------
| A second worker racing the same promotion, in its own process
|--------------------------------------------------------------------------
|
| Run by the concurrency tests as: php notify-worker.php <reservation id>
|
| It boots the application, opens its own database connection and runs
| App\Listeners\NotifyMemberOfReadyHold for the given reservation, exactly as
| a queue worker handling a redelivered ReservationReady would. If another
| transaction holds the row lock its claiming UPDATE needs, it blocks here,
| in this process, while the test carries on in its own.
|
| It prints one line of JSON saying whether it sent anything. "Sent" is
| counted by watching the notification sender rather than by looking at the
| column afterwards: the column is what the two processes are fighting over,
| so reading it back would not distinguish "I sent" from "the other one did".
|
*/

use App\Events\ReservationReady;
use App\Listeners\NotifyMemberOfReadyHold;
use App\Models\Reservation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;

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
config(["database.connections.{$connection}.application_name" => 'notify-worker']);

// Nothing must actually leave this process: the mail transport is the array
// one, and the queue is sync so the send happens here where it can be counted.
config(['mail.default' => 'array', 'queue.default' => 'sync']);

[, $reservationId] = $argv;

$sent = 0;

Event::listen(NotificationSending::class, function () use (&$sent): void {
    $sent++;
});

$reservation = Reservation::query()->findOrFail($reservationId);

app(NotifyMemberOfReadyHold::class)->handle(new ReservationReady($reservation));

echo json_encode(['outcome' => $sent > 0 ? 'sent' : 'skipped', 'sends' => $sent]);
