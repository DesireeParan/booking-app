<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| The library's daily schedule
|--------------------------------------------------------------------------
|
| Three commands, all on the library's own clock, in the order a day runs:
|
| | Time (Asia/Manila) | Command | What it does |
| | --- | --- | --- |
| | 00:30 | library:expire-holds | Lets uncollected holds lapse; passes each copy to the next member |
| | 08:00 | library:send-overdue-notices | Notifies members of overdue loans, with the fine so far |
| | 09:00 | library:send-due-reminders | Reminds members whose loans fall due tomorrow |
|
| The same table, with the reasoning, is in docs/queues-and-mail.md.
|
| timezone(config('library.timezone')) on every entry is what makes these the
| library's hours rather than UTC's. It is the same config the fine, the
| overdue rule and the hold period read, for the same reason: app.timezone
| stays UTC because that is how timestamps are stored, which says nothing
| about when the library's day turns over. Without it, 09:00 would be 17:00 in
| Manila and every "due tomorrow" email would arrive on the evening of the day
| it was about.
|
| withoutOverlapping() on every entry keeps a slow run from being started
| again on top of itself. All three are safe to run twice — an expired hold is
| skipped rather than released again, and both notice commands claim each row
| with a conditional UPDATE before sending — so this is about not doing the
| same work twice rather than about correctness. A lock that is somehow never
| released would otherwise silence the command for good, so each is given an
| explicit expiry a little longer than any plausible run.
|
*/

/*
| 00:30 — expiring uncollected holds.
|
| The time follows from what a hold is. A hold lasts whole calendar days on
| the library clock (App\Actions\ExpireHold::hasLapsed()), so the earliest
| moment any hold can have run out is the instant a new library day begins:
| before midnight there is nothing to expire, and every minute after it is a
| minute a copy sits behind the counter that somebody else could be reading.
|
| It is also the only time of day a member can never be surprised by. A member
| whose hold ends today keeps the copy through the whole of today, walks in at
| any hour, and collects it; the hold is only ever taken away overnight, when
| the library is shut and nobody is on their way in. Running this in the
| afternoon would mean a member losing a book part-way through the last day
| they were promised, which is the one outcome a librarian could not defend.
|
| The half hour of slack past midnight is there so the run is unambiguously
| inside the new day on the library clock even if the server's own clock is a
| little out, rather than landing on the boundary itself.
*/
Schedule::command('library:expire-holds')
    ->dailyAt('00:30')
    ->timezone(config('library.timezone'))
    ->withoutOverlapping(30);

/*
| 08:00 — overdue notices.
|
| Before the reminders, and for a reason: a member with an overdue book is
| already losing money every day, so of the two messages this is the one that
| is worth reading first. Running it at the top of the working day also means
| the notice and the desk it asks the member to walk to are open at the same
| time — a member who reads "please return it" at 8am can act on it today,
| whereas one who reads it at 9pm has a night to think about a fine that is
| still growing and nothing they can do.
|
| It is not run at midnight with the holds, even though that is when a loan
| technically turns overdue, because nobody wants a bill at 00:30. The loan
| became overdue on the library calendar at midnight either way; this is only
| about when the member hears it.
*/
Schedule::command('library:send-overdue-notices')
    ->dailyAt('08:00')
    ->timezone(config('library.timezone'))
    ->withoutOverlapping(30);

/*
| 09:00 — due-soon reminders.
|
| Mid-morning, on the day before the book is due. The reminder exists to be
| acted on, and the two things a member can do about it — walk the book back,
| or renew it — both want a whole working day in front of them. 9am gives
| them that: the message is at the top of the inbox when they sit down, the
| library is open, and the due date is still a day away, so there is no fine
| at stake yet and no reason to panic.
|
| It is deliberately not 00:30, where the expiry command runs. A member
| reading "your book is due tomorrow" timestamped half past midnight learns
| nothing they could not have learned at nine, and has either been woken by
| it or will find it buried under a night's mail by morning. Half past
| midnight is right for expiring a hold because nobody is awake to be
| surprised by it; that is exactly what makes it wrong for a message meant to
| be read.
|
| Running an hour after the overdue notices keeps the two apart, so a member
| who has one book overdue and another due tomorrow gets two messages about
| two different books rather than a pair arriving together and reading as one
| confusing dunning letter.
*/
Schedule::command('library:send-due-reminders')
    ->dailyAt('09:00')
    ->timezone(config('library.timezone'))
    ->withoutOverlapping(30);
