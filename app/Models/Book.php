<?php

namespace App\Models;

use App\Models\Concerns\HasTranslatedAttributes;
use Database\Factories\BookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['title', 'isbn', 'description', 'published_year', 'cover_path', 'replacement_cost', 'category_id'])]
class Book extends Model
{
    /** @use HasFactory<BookFactory> */
    use HasFactory;

    use HasTranslatedAttributes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'description' => 'array',
            'published_year' => 'integer',
            'replacement_cost' => 'decimal:2',
        ];
    }

    /**
     * Narrow the query to books whose title, or whose description in the
     * language this request is running in, contains the term.
     *
     * This is the one definition of catalogue search. The catalogue page and
     * the GraphQL books query both call it, so they cannot drift apart.
     * Postgres, which the application runs on, needs ILIKE for a match that
     * ignores case. Other drivers, which have no ILIKE, get LIKE; SQLite's
     * already ignores ASCII case.
     *
     * @param  Builder<Book>  $query
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        $operator = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $pattern = '%'.$term.'%';

        $query->where(function (Builder $matches) use ($operator, $pattern): void {
            $matches
                ->where('title', $operator, $pattern)
                ->orWhere('description->'.app()->getLocale(), $operator, $pattern);
        });
    }

    /**
     * The blurb in the language this request is running in.
     */
    public function translatedDescription(): ?string
    {
        return $this->translated('description');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsToMany<Author, $this>
     */
    public function authors(): BelongsToMany
    {
        return $this->belongsToMany(Author::class);
    }

    /**
     * @return HasMany<BookCopy, $this>
     */
    public function copies(): HasMany
    {
        return $this->hasMany(BookCopy::class);
    }

    /**
     * @return HasMany<Reservation, $this>
     */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }
}
