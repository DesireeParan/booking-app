<?php

namespace App\Http\Requests;

use App\Models\Loan;
use Illuminate\Foundation\Http\FormRequest;

class StoreLoanRequest extends FormRequest
{
    /**
     * Only staff may lend a copy out at the desk.
     */
    public function authorize(): bool
    {
        return $this->user()->can('checkOut', Loan::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'barcode' => ['required', 'string', 'exists:book_copies,barcode'],
            'member_id' => ['required', 'integer', 'exists:users,id'],
        ];
    }
}
