<?php

namespace App\Http\Controllers;

use App\Enums\CopyStatus;
use App\Http\Resources\PublicBookResource;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LandingController extends Controller
{
    /**
     * How many recent additions the landing page shows in its row.
     */
    private const RECENT_COUNT = 5;

    /**
     * Show the library's public front page.
     *
     * A signed-in member has their own dashboard, so they are sent there
     * rather than shown the page that invites them to join.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('dashboard');
        }

        $recent = Book::query()
            ->with(['category', 'authors'])
            ->withCount([
                'copies',
                'copies as available_copies_count' => fn (Builder $query) => $query
                    ->where('status', CopyStatus::Available),
            ])
            ->latest('id')
            ->limit(self::RECENT_COUNT)
            ->get();

        return Inertia::render('guest/Landing', [
            'recent' => PublicBookResource::collection($recent),
            'categories' => $this->categories(),
            'stats' => $this->stats(),
        ]);
    }

    /**
     * The categories, each with how many titles sit in it.
     *
     * The count is a count of titles, which names nobody, so it is as public
     * as the category itself.
     *
     * @return list<array{id: int, name: string|null, books_count: int}>
     */
    private function categories(): array
    {
        $categories = Category::query()
            ->withCount('books')
            ->get()
            ->all();

        // array_map over a list gives back a list, which is the shape this
        // method promises. Mapping the Collection instead would keep its
        // keys, and so could not be shown to be sequential.
        return array_map(
            fn (Category $category): array => [
                'id' => $category->id,
                'name' => $category->translated('name'),
                'books_count' => $category->books_count,
            ],
            array_values($categories),
        );
    }

    /**
     * The headline numbers the design shows under the title.
     *
     * These are totals over the whole collection. A total cannot be traced to
     * a member or to a particular copy, so none of it is internal.
     *
     * @return array{titles: int, categories: int, copies: int, available: int}
     */
    private function stats(): array
    {
        return [
            'titles' => Book::query()->count(),
            'categories' => Category::query()->count(),
            'copies' => BookCopy::query()->count(),
            'available' => BookCopy::query()
                ->where('status', CopyStatus::Available)
                ->count(),
        ];
    }
}
