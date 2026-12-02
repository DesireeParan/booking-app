<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexMyLoanRequest;
use App\Http\Resources\LoanResource;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Inertia\Inertia;
use Inertia\Response;

class MyLoanController extends Controller
{
    /**
     * How many loans fill one page.
     */
    private const PER_PAGE = 10;

    /**
     * Show the loans belonging to the member making the request.
     *
     * The query starts at $request->user()->loans(), so the only rows it can
     * ever reach are that member's own. No identifier from the request takes
     * any part in deciding whose loans are loaded.
     */
    public function index(IndexMyLoanRequest $request): Response
    {
        $filters = $request->filters();

        $loans = $request->user()
            ->loans()
            ->with(['bookCopy.book.category', 'bookCopy.book.authors', 'fine'])
            ->when($filters['status'] === 'active', fn (Builder $query) => $query
                ->whereNull('returned_at'))
            ->when($filters['status'] === 'returned', fn (Builder $query) => $query
                ->whereNotNull('returned_at'))
            ->when($filters['status'] === 'overdue', fn (Builder $query) => $query
                ->whereNull('returned_at')
                ->where('due_at', '<', now()))
            ->when($filters['status'] === null, fn (Builder $query) => $query
                ->orderByRaw('case when returned_at is null then 0 else 1 end'))
            ->orderByDesc('borrowed_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('my/Loans', [
            'loans' => LoanResource::collection($loans),
            'filters' => $filters,
        ]);
    }
}
