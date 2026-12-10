<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/*
|--------------------------------------------------------------------------
| The registered schedule itself
|--------------------------------------------------------------------------
|
| Every other test of the three scheduled commands invokes them directly, so
| all of them stay green no matter what routes/console.php says. These tests
| assert the registration: that each command is registered, at which time, on
| which clock, and without overlapping.
|
| The timezone is the point. An expression alone does not pin a time: "30 0 *
| * *" is 00:30 in whatever zone the event carries, so dropping
| timezone(config('library.timezone')) changes nothing about the expression
| and moves hold expiry from half past midnight Manila to 8am Manila — taking
| books from members on their way in (decision 013). Each command is therefore
| asserted three ways: the expression, the timezone, and the real UTC instant
| the two produce together, which is the only one of the three that no single
| mutation can satisfy on its own.
|
| See docs/known-gaps.md, "The schedule registration is untested".
*/

/**
 * The registered event for an artisan command, by name.
 *
 * Event::$command is the whole shell line — an absolute path to the PHP
 * binary, then "artisan", then the command — so it is matched on the command
 * name rather than compared whole.
 */
function scheduledEvent(string $command): Event
{
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, $command))
        ->values();

    expect($events)->toHaveCount(1, "Expected exactly one scheduled [{$command}] entry.");

    return $events->first();
}

/**
 * The next time an event runs, as a real instant in UTC.
 *
 * nextRunDate() resolves the expression against the event's own timezone, so
 * this collapses expression and timezone into the single fact that matters:
 * the moment the command actually fires.
 *
 * The default anchor is the evening of 31 May UTC, which is the small hours
 * of 1 June in Manila — before all three of the day's runs, so each resolves
 * to its own time on the same library day rather than one of them rolling
 * into the next. June is deliberate: Asia/Manila does not observe daylight
 * saving, so there is no transition for this to land near either way.
 */
function nextRunInUtc(Event $event, string $after = '2026-05-31 16:00:00'): string
{
    return $event->nextRunDate($after)->setTimezone('UTC')->toDateTimeString();
}

it('registers exactly the three library commands and nothing else', function () {
    $commands = collect(app(Schedule::class)->events())
        ->map(fn (Event $event): string => (string) $event->command)
        ->filter(fn (string $command): bool => str_contains($command, 'library:'))
        ->map(fn (string $command): string => str($command)->afterLast(' ')->trim('"')->value())
        ->sort()
        ->values()
        ->all();

    expect($commands)->toBe([
        'library:expire-holds',
        'library:send-due-reminders',
        'library:send-overdue-notices',
    ]);
});

/*
| 00:30 Manila — expiring uncollected holds.
|
| The time a hold lapses. Wrong by hours in either direction and a member
| either loses a copy during a day they were promised, or a copy sits behind
| the counter that the next member could be reading (decision 013).
*/
describe('library:expire-holds', function () {
    it('is registered at 00:30 on the library clock', function () {
        $event = scheduledEvent('library:expire-holds');

        expect($event->expression)->toBe('30 0 * * *')
            ->and($event->timezone)->toBe('Asia/Manila');
    });

    it('fires at half past midnight in Manila, which is 16:30 UTC the day before', function () {
        expect(nextRunInUtc(scheduledEvent('library:expire-holds')))
            ->toBe('2026-05-31 16:30:00');
    });

    it('does not start a second run on top of a slow one', function () {
        $event = scheduledEvent('library:expire-holds');

        expect($event->withoutOverlapping)->toBeTrue()
            ->and($event->expiresAt)->toBe(30);
    });
});

/*
| 08:00 Manila — overdue notices. The top of the working day, so the member
| can act on it while the desk they are asked to walk to is open.
*/
describe('library:send-overdue-notices', function () {
    it('is registered at 08:00 on the library clock', function () {
        $event = scheduledEvent('library:send-overdue-notices');

        expect($event->expression)->toBe('0 8 * * *')
            ->and($event->timezone)->toBe('Asia/Manila');
    });

    it('fires at 8am in Manila, which is midnight UTC', function () {
        expect(nextRunInUtc(scheduledEvent('library:send-overdue-notices')))
            ->toBe('2026-06-01 00:00:00');
    });

    it('does not start a second run on top of a slow one', function () {
        $event = scheduledEvent('library:send-overdue-notices');

        expect($event->withoutOverlapping)->toBeTrue()
            ->and($event->expiresAt)->toBe(30);
    });
});

/*
| 09:00 Manila — due-soon reminders. An hour after the overdue notices, so a
| member with one book overdue and another due tomorrow gets two messages
| about two books rather than a pair that reads as one dunning letter.
*/
describe('library:send-due-reminders', function () {
    it('is registered at 09:00 on the library clock', function () {
        $event = scheduledEvent('library:send-due-reminders');

        expect($event->expression)->toBe('0 9 * * *')
            ->and($event->timezone)->toBe('Asia/Manila');
    });

    it('fires at 9am in Manila, which is 01:00 UTC', function () {
        expect(nextRunInUtc(scheduledEvent('library:send-due-reminders')))
            ->toBe('2026-06-01 01:00:00');
    });

    it('does not start a second run on top of a slow one', function () {
        $event = scheduledEvent('library:send-due-reminders');

        expect($event->withoutOverlapping)->toBeTrue()
            ->and($event->expiresAt)->toBe(30);
    });
});

/*
| The ordering within a day is itself a decision: holds expire overnight, then
| the overdue notices, then the reminders an hour later. Asserting the three
| times separately would leave a swap between two of them green if both were
| changed to each other's time, so the order is asserted as one fact.
*/
it('runs the three commands in the order a library day goes', function () {
    $order = collect([
        'library:expire-holds',
        'library:send-overdue-notices',
        'library:send-due-reminders',
    ])->map(fn (string $command): string => nextRunInUtc(scheduledEvent($command)));

    expect($order->all())->toBe([
        '2026-05-31 16:30:00',
        '2026-06-01 00:00:00',
        '2026-06-01 01:00:00',
    ]);
});

/*
| The times are the library's, not the application's. app.timezone stays UTC
| because that is how timestamps are stored, which says nothing about when the
| library's day turns over (decision 009). This asserts the schedule reads the
| library clock rather than happening to agree with a hardcoded zone.
*/
it('takes its timezone from the library config, not from app.timezone', function () {
    expect(config('app.timezone'))->toBe('UTC');

    foreach (app(Schedule::class)->events() as $event) {
        if (! str_contains((string) $event->command, 'library:')) {
            continue;
        }

        expect($event->timezone)->toBe(config('library.timezone'));
    }
});
