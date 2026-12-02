<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RenewMyLoanRequest extends FormRequest
{
    /**
     * Only the member who borrowed the copy may renew it from their own page.
     */
    public function authorize(): bool
    {
        return $this->user()->can('renew', $this->route('loan'));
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
