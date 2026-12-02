<?php

namespace App\Http\Controllers;

use App\Enums\CopyStatus;
use App\Http\Requests\IndexBookRequest;
use App\Http\Resources\BookDetailResource;
use App\Http\Resources\BookResource;
use App\Models\Book;
use App\Models\Category;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BookController extends Controller
{
    /**
     * How many books fill one page of the catalogue.
     */
    private const PER_PAGE = 12;

    /**
     * Maps the sort values the Form Request allows onto a real column and
     * direction. Nothing outside this map can ever reach the query builder.
     *
     * @var array<string, array{string, 'asc'|'desc'}>
     */
    private const SORTS = [
        'title' => ['title', 'asc'],
        '-title' => ['title', 'desc'],
        'published_year' => ['published_year', 'asc'],
        '-published_year' => ['published_year', 'desc'],
    ];

    /**
     * Show the browsable, filterable catalogue of books.
     */
    public function index(IndexBookRequest $request): Response
    {
        $filters = $request->filters();

        $books = Book::query()
            ->with(['category', 'authors'])
            ->withCount([
                'copies',
                'copies as available_copies_count' => fn (Builder $query) => $query
                    ->where('status', CopyStatus::Available),
            ])
            ->when($filters['search'], fn (Builder $query, string $search) => $query
                ->where(function (Builder $matches) use ($search): void {
                    $operator = $this->caseInsensitiveLike();
                    $term = '%'.$search.'%';

                    $matches
                        ->where('title', $operator, $term)
                        ->orWhere('description->'.app()->getLocale(), $operator, $term);
                }))
            ->when($filters['category'], fn (Builder $query, int $category) => $query
                ->where('category_id', $category))
            ->when($filters['available'], fn (Builder $query) => $query
                ->whereHas('copies', fn (Builder $copies) => $copies
                    ->where('status', CopyStatus::Available)))
            ->orderBy(...$this->sortColumn($filters['sort']))
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('books/Index', [
            'books' => BookResource::collection($books),
            'filters' => $filters,
            'categories' => Category::query()
                ->get()
                ->map(fn (Category $category): array => [
                    'id' => $category->id,
                    'name' => $category->translated('name'),
                ])
                ->all(),
        ]);
    }

    /**
     * Show a single book with its authors and physical copies.
     */
    public function show(Book $book): Response
    {
        $book->load(['category', 'authors', 'copies'])
            ->loadCount([
                'copies',
                'copies as available_copies_count' => fn (Builder $query) => $query
                    ->where('status', CopyStatus::Available),
            ]);

        return Inertia::render('books/Show', [
            'book' => new BookDetailResource($book),
        ]);
    }

    /**
     * Translate a validated sort value into a column and a direction.
     *
     * @return array{string, 'asc'|'desc'}
     */
    private function sortColumn(?string $sort): array
    {
        return self::SORTS[$sort] ?? self::SORTS['title'];
    }

    /**
     * The operator that matches text regardless of case on this connection.
     *
     * Postgres, which the application runs on, needs ILIKE. SQLite, which the
     * test suite runs on, already ignores case for ASCII in LIKE and has no
     * ILIKE at all.
     */
    private function caseInsensitiveLike(): string
    {
        return DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }
}
