<?php

namespace App\Http\Requests;

use App\Models\Loan;
use Illuminate\Foundation\Http\FormRequest;

class ReturnLoanRequest extends FormRequest
{
    /**
     * Only staff may take a copy back at the desk.
     */
    public function authorize(): bool
    {
        return $this->user()->can('checkIn', $this->route('loan'));
    }

    /**
     * The loan comes from the URL, so there is nothing in the body to check.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [];
    }
}
