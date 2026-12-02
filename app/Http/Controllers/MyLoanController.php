<?php

namespace App\Http\Controllers;

use App\Actions\RenewLoan;
use App\Exceptions\RenewalRefused;
use App\Http\Requests\IndexMyLoanRequest;
use App\Http\Requests\RenewMyLoanRequest;
use App\Http\Resources\LoanResource;
use App\Models\Loan;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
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
                ->overdue())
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

    /**
     * Renew one of the member's own loans.
     *
     * Whose loan it is was settled by the form request through the policy. The
     * rules are in RenewLoan; a refusal comes back as a validation error on
     * `loan`, so the reason reaches the page like any other mistake.
     *
     * @throws ValidationException
     */
    public function renew(RenewMyLoanRequest $request, Loan $loan, RenewLoan $renewLoan): RedirectResponse
    {
        try {
            $renewLoan->handle($loan, $request->user());
        } catch (RenewalRefused $refusal) {
            throw ValidationException::withMessages([
                'loan' => $refusal->getMessage(),
            ]);
        }

        return back()->with('success', __('Loan renewed.'));
    }
}
