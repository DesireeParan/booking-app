<?php

namespace App\Http\Controllers;

use App\Actions\BorrowBook;
use App\Exceptions\BorrowingRefused;
use App\Http\Requests\StoreLoanRequest;
use App\Models\BookCopy;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

class LoanController extends Controller
{
    /**
     * Lend a copy to a member at the check-out desk.
     *
     * The controller only finds the two records and reports the outcome. Every
     * rule about whether the loan is allowed lives in BorrowBook. A refusal
     * comes back as a validation error on the field it concerns, so the
     * message reaches the form like any other mistake in the input.
     *
     * @throws ValidationException
     */
    public function store(StoreLoanRequest $request, BorrowBook $borrowBook): RedirectResponse
    {
        $copy = BookCopy::query()->where('barcode', $request->validated('barcode'))->firstOrFail();
        $member = User::query()->whereKey($request->validated('member_id'))->firstOrFail();

        try {
            $borrowBook->handle($member, $copy);
        } catch (BorrowingRefused $refusal) {
            throw ValidationException::withMessages([
                $refusal->field() => $refusal->getMessage(),
            ]);
        }

        return back()->with('success', __('Loan recorded.'));
    }
}
