<?php

namespace App\Http\Controllers;

use App\Enums\CopyStatus;
use App\Http\Requests\IndexBookRequest;
use App\Http\Resources\BookDetailResource;
use App\Http\Resources\BookResource;
use App\Http\Resources\PublicBookDetailResource;
use App\Http\Resources\PublicBookResource;
use App\Models\Book;
use App\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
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
        // Fewest on the shelf first, which is what the design calls for. The
        // column is the alias withCount() adds below, not a real column.
        'available' => ['available_copies_count', 'asc'],
    ];

    /**
     * Show the browsable, filterable catalogue of books.
     */
    public function index(IndexBookRequest $request): Response
    {
        $filters = $request->filters();
        $isGuest = $request->user() === null;

        $books = Book::query()
            ->with(['category', 'authors'])
            ->withCount([
                'copies',
                'copies as available_copies_count' => fn (Builder $query) => $query
                    ->where('status', CopyStatus::Available),
            ])
            ->when($filters['search'], fn (Builder $query, string $search) => $query
                ->search($search))
            ->when($filters['category'], fn (Builder $query, int $category) => $query
                ->where('category_id', $category))
            ->when($filters['available'], fn (Builder $query) => $query
                ->whereHas('copies', fn (Builder $copies) => $copies
                    ->where('status', CopyStatus::Available)))
            ->orderBy(...$this->sortColumn($filters['sort']))
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render($isGuest ? 'guest/Catalogue' : 'books/Index', [
            'books' => $isGuest
                ? PublicBookResource::collection($books)
                : BookResource::collection($books),
            'filters' => $filters,
            'categories' => Category::query()
                ->withCount('books')
                ->get()
                ->map(fn (Category $category): array => [
                    'id' => $category->id,
                    'name' => $category->translated('name'),
                    'books_count' => $category->books_count,
                ])
                ->all(),
        ]);
    }

    /**
     * Show a single book with its authors and physical copies.
     */
    public function show(Request $request, Book $book): Response
    {
        $isGuest = $request->user() === null;

        // A guest never has the copy rows loaded, so the barcodes they carry
        // are never read out of the database on a public request. The counts
        // are enough to tell a guest how many copies are free.
        $book->load($isGuest ? ['category', 'authors'] : ['category', 'authors', 'copies'])
            ->loadCount([
                'copies',
                'copies as available_copies_count' => fn (Builder $query) => $query
                    ->where('status', CopyStatus::Available),
            ]);

        return $isGuest
            ? Inertia::render('guest/Show', ['book' => new PublicBookDetailResource($book)])
            : Inertia::render('books/Show', ['book' => new BookDetailResource($book)]);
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
}
