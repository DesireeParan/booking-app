<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RenewLoanAtDeskRequest extends FormRequest
{
    /**
     * Only staff may renew on a member's behalf at the desk.
     */
    public function authorize(): bool
    {
        return $this->user()->can('renewForMember', $this->route('loan'));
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
