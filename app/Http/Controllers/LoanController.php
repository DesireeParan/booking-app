<?php

namespace App\Http\Controllers;

use App\Actions\BorrowBook;
use App\Actions\RenewLoan;
use App\Actions\ReturnBook;
use App\Exceptions\BorrowingRefused;
use App\Exceptions\RenewalRefused;
use App\Exceptions\ReturnRefused;
use App\Http\Requests\RenewLoanAtDeskRequest;
use App\Http\Requests\ReturnLoanRequest;
use App\Http\Requests\StoreLoanRequest;
use App\Models\BookCopy;
use App\Models\Loan;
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

    /**
     * Take a copy back at the return desk.
     *
     * As with store(), the rules live in the action. A refusal comes back as
     * a validation error on the loan id, so the form shows the reason.
     *
     * @throws ValidationException
     */
    public function returnBook(ReturnLoanRequest $request, Loan $loan, ReturnBook $returnBook): RedirectResponse
    {
        try {
            $returnBook->handle($loan, $request->user());
        } catch (ReturnRefused $refusal) {
            throw ValidationException::withMessages([
                'loan_id' => $refusal->getMessage(),
            ]);
        }

        return back()->with('success', __('Return recorded.'));
    }

    /**
     * Renew a member's loan on their behalf at the desk.
     *
     * The same RenewLoan action as the member's own page, with no staff
     * exemption: a refusal comes back as a validation error on the loan id.
     *
     * @throws ValidationException
     */
    public function renew(RenewLoanAtDeskRequest $request, Loan $loan, RenewLoan $renewLoan): RedirectResponse
    {
        try {
            $renewLoan->handle($loan, $request->user());
        } catch (RenewalRefused $refusal) {
            throw ValidationException::withMessages([
                'loan_id' => $refusal->getMessage(),
            ]);
        }

        return back()->with('success', __('Loan renewed.'));
    }
}
