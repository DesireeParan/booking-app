<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use Database\Factories\ReservationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $book_id
 * @property int|null $copy_id
 * @property ReservationStatus $status
 * @property Carbon|null $notified_at
 * @property Carbon|null $expires_at
 * @property int|null $queue_position
 */
#[Fillable(['user_id', 'book_id', 'copy_id', 'status', 'notified_at', 'expires_at'])]
class Reservation extends Model
{
    /** @use HasFactory<ReservationFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ReservationStatus::class,
            'notified_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Select each waiting reservation's place in the queue for its book.
     *
     * The position is one correlated subquery attached to the SELECT that
     * fetches the page, so a page of ten reservations is still a single
     * query rather than a count per row. A reservation that is not waiting
     * has no place in a queue, so it comes back as null: the subquery counts
     * nothing for it rather than handing it the number it would have had.
     * Reading the attribute is therefore enough, and no caller has to
     * re-check the status to avoid showing a queue place to a member whose
     * reservation is already ready, fulfilled, expired or cancelled.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeWithQueuePosition(Builder $query): void
    {
        $query
            ->addSelect('reservations.*')
            ->addSelect(['queue_position' => self::query()
                ->from('reservations as ahead')
                ->selectRaw('case when reservations.status = ? then count(*) + 1 end', [ReservationStatus::Waiting->value])
                ->whereColumn('ahead.book_id', 'reservations.book_id')
                ->whereColumn('ahead.id', '<', 'reservations.id')
                ->where('ahead.status', ReservationStatus::Waiting)
                ->getQuery(),
            ]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Book, $this>
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /**
     * The copy being kept at the desk for this reservation, once it is ready.
     *
     * @return BelongsTo<BookCopy, $this>
     */
    public function copy(): BelongsTo
    {
        return $this->belongsTo(BookCopy::class, 'copy_id');
    }
}
