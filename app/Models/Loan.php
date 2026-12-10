<?php

namespace App\Models;

use App\Actions\CalculateLateFine;
use Carbon\CarbonInterface;
use Database\Factories\LoanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $book_copy_id
 * @property Carbon $borrowed_at
 * @property Carbon $due_at
 * @property Carbon|null $returned_at
 * @property int $renewals
 * @property Carbon|null $due_reminder_sent_at
 * @property Carbon|null $overdue_notice_sent_at
 */
#[Fillable(['user_id', 'book_copy_id', 'borrowed_at', 'due_at', 'returned_at', 'renewals'])]
class Loan extends Model
{
    /** @use HasFactory<LoanFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'borrowed_at' => 'datetime',
            'due_at' => 'datetime',
            'returned_at' => 'datetime',
            'renewals' => 'integer',
            'due_reminder_sent_at' => 'datetime',
            'overdue_notice_sent_at' => 'datetime',
        ];
    }

    /**
     * Whether this loan is overdue: the one definition, used everywhere.
     *
     * Overdue means the copy is still out and it is **at least one calendar
     * day past `due_at` on the library's clock** (`library.timezone`), the
     * same measure a late fine uses (`CalculateLateFine::daysLate()`). It is
     * not "the due timestamp has passed".
     *
     * So a loan due at 9am Monday is not overdue at 3pm Monday: that is still
     * a moment it could be returned without a fine, so it is not a moment to
     * show an overdue badge, refuse a renewal, or block borrowing. From
     * Tuesday on the library's calendar it is overdue everywhere at once.
     *
     * Every caller asks this method rather than comparing `due_at` itself, so
     * the badge, `can_renew`, the fine and the borrow refusal cannot disagree.
     * The query-side equivalent is the `overdue` scope below; the two are kept
     * to the same rule by `firstOverdueMomentUtc()`.
     */
    public function isOverdue(): bool
    {
        return $this->returned_at === null && $this->daysOverdue() > 0;
    }

    /**
     * How many calendar days overdue this loan is on the library's clock,
     * counting from `due_at` to now. Zero when it is not overdue.
     */
    public function daysOverdue(): int
    {
        return app(CalculateLateFine::class)->daysLate($this->due_at, Carbon::now());
    }

    /**
     * Limit the query to loans that are overdue, by the same rule isOverdue()
     * applies in PHP.
     *
     * A loan is overdue once the library's calendar has turned past the day
     * `due_at` falls on. In SQL that is exactly: still out, and `due_at`
     * earlier than the start of today on the library clock, expressed in UTC
     * (the timezone the column is stored in). A loan due at 9am Monday is
     * therefore not matched during Monday and is matched from Tuesday.
     *
     * @param  Builder<Loan>  $query
     */
    public function scopeOverdue(Builder $query): void
    {
        $query->whereNull('returned_at')
            ->where('due_at', '<', self::firstOverdueMomentUtc());
    }

    /**
     * The earliest `due_at` that counts as overdue right now: midnight at the
     * start of today on the library's clock, as a UTC timestamp.
     *
     * Anything due before that instant fell on an earlier library day, so the
     * calendar has turned past it. Anything due at or after it is due today or
     * later and is not overdue yet. This is the single place the PHP rule and
     * the SQL rule meet, so the `overdue` scope and isOverdue() agree.
     */
    public static function firstOverdueMomentUtc(): CarbonInterface
    {
        return Carbon::now(config('library.timezone'))
            ->startOfDay()
            ->setTimezone('UTC');
    }

    /**
     * Limit the query to loans falling due exactly `library.reminder_days_before`
     * library days from now: the loans a due-soon reminder is for.
     *
     * The window is **one whole library day**, not a moment. A loan is due
     * "tomorrow" if its `due_at` falls anywhere inside tomorrow on the
     * library's calendar, because that is the day the member will be told —
     * a loan due at 9am tomorrow and one due at 11pm tomorrow are both due
     * tomorrow, and a reminder that only caught one of them would be a
     * reminder that quietly depended on the hour a book happened to be lent.
     *
     * The bounds are the same construction `scopeOverdue` uses: a library-clock
     * midnight converted to UTC, because `due_at` is stored in UTC. Taking the
     * day boundaries on the library clock is what keeps this consistent with
     * how overdue and fines are counted, rather than with UTC's midnight,
     * which falls at 8am in Manila and would put a third of each day's loans
     * in the wrong bucket.
     *
     * Loans already returned are excluded, and so are loans already overdue:
     * the lower bound of the window is at or after the start of today, and an
     * overdue loan is due strictly before the start of today, so the two
     * scopes can never match the same row. That is a property of the dates,
     * not a filter — see the test "a loan already overdue gets no due-soon
     * reminder".
     *
     * @param  Builder<Loan>  $query
     */
    public function scopeDueSoon(Builder $query): void
    {
        $daysAhead = (int) config('library.reminder_days_before');

        $startOfTargetDay = Carbon::now(config('library.timezone'))
            ->startOfDay()
            ->addDays($daysAhead);

        $query->whereNull('returned_at')
            ->where('due_at', '>=', $startOfTargetDay->copy()->setTimezone('UTC'))
            ->where('due_at', '<', $startOfTargetDay->copy()->addDay()->setTimezone('UTC'));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<BookCopy, $this>
     */
    public function bookCopy(): BelongsTo
    {
        return $this->belongsTo(BookCopy::class);
    }

    /**
     * @return HasOne<Fine, $this>
     */
    public function fine(): HasOne
    {
        return $this->hasOne(Fine::class);
    }
}
