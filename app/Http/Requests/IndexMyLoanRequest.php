<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexMyLoanRequest extends FormRequest
{
    /**
     * Every signed-in user may look at their own loans. Which loans those are
     * is decided by the controller from the authenticated user, never from
     * anything in this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the query string.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(self::statusOptions())],
        ];
    }

    /**
     * The status filters this page accepts.
     *
     * @return list<string>
     */
    public static function statusOptions(): array
    {
        return ['active', 'returned', 'overdue'];
    }

    /**
     * The filters the page should echo back to the user interface.
     *
     * @return array{status: ?string}
     */
    public function filters(): array
    {
        return [
            'status' => $this->validated('status'),
        ];
    }
}
