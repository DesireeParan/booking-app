<?php

namespace App\Models;

use App\Enums\CopyStatus;
use Database\Factories\BookCopyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $barcode
 * @property CopyStatus $status
 */
#[Fillable(['book_id', 'barcode', 'status'])]
class BookCopy extends Model
{
    /** @use HasFactory<BookCopyFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CopyStatus::class,
        ];
    }

    /**
     * Narrow the query to copies that are on the shelf and free to borrow.
     *
     * This is the one definition of "available". The catalogue, the book
     * page and the GraphQL availability count all go through it, so they
     * cannot drift apart.
     *
     * @param  Builder<BookCopy>  $query
     */
    public function scopeAvailable(Builder $query): void
    {
        $query->where('status', CopyStatus::Available);
    }

    /**
     * @return BelongsTo<Book, $this>
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /**
     * @return HasMany<Loan, $this>
     */
    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }

    /**
     * The reservations that point at this copy as the one being kept for them.
     *
     * @return HasMany<Reservation, $this>
     */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class, 'copy_id');
    }
}
