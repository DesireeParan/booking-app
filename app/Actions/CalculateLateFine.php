<?php

namespace App\Actions;

use App\Models\Book;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Works out what a late return costs: the one place the fine rule is written.
 *
 * ReturnBook calls it to charge a real return, and the demo seeder calls it so
 * the fines it plants are exactly what the application would have charged for
 * the same dates. There is no second copy of the rule to drift from this one.
 */
class CalculateLateFine
{
    /**
     * The fine for a copy of this book due at $dueAt and back at $returnedAt.
     *
     * The daily rate times the calendar days late, but never more than it
     * costs to replace the book. Zero when the copy is not late.
     */
    public function handle(CarbonInterface $dueAt, CarbonInterface $returnedAt, Book $book): float
    {
        return min(
            $this->daysLate($dueAt, $returnedAt) * (float) config('library.fine_per_day'),
            $this->replacementCost($book),
        );
    }

    /**
     * How many calendar days late a return is, never less than zero.
     *
     * Days are calendar days, not 24-hour blocks: a copy due on Monday and
     * back at any time on Tuesday is 1 day late, even if that is only a few
     * minutes after midnight, and one back later on Monday itself is not late
     * at all.
     */
    public function daysLate(CarbonInterface $dueAt, CarbonInterface $returnedAt): int
    {
        return max(0, (int) round(
            $this->dayOnLibraryClock($dueAt)->diffInDays($this->dayOnLibraryClock($returnedAt), false),
        ));
    }

    /**
     * The calendar day a moment falls on, as a midnight that is safe to
     * subtract from another.
     *
     * Days are counted by the library's own calendar, config('library.timezone')
     * (Asia/Manila), which is what a member standing at the desk experiences:
     * 7am on Tuesday is Tuesday, even though it is still 11pm Monday in UTC.
     * config('app.timezone') plays no part. It stays UTC because timestamps are
     * stored in UTC, and that says nothing about which day a return falls on.
     * Both moments are converted to the library timezone, their date is read
     * there, and the two dates are then pinned to UTC midnight so that the
     * difference between them is always a whole number of days.
     */
    private function dayOnLibraryClock(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::parse(
            $moment->copy()->setTimezone(config('library.timezone'))->toDateString(),
            'UTC',
        );
    }

    /**
     * What it would cost to replace the book: its own price when it has one,
     * the library-wide default when it does not.
     */
    private function replacementCost(Book $book): float
    {
        return (float) ($book->replacement_cost ?? config('library.default_replacement_cost'));
    }
}
