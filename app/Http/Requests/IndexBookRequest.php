<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexBookRequest extends FormRequest
{
    /**
     * Every signed-in user is allowed to browse the catalogue.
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
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'available' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(self::sortOptions())],
        ];
    }

    /**
     * The sort values the catalogue accepts, in "field" or "-field" form.
     *
     * @return list<string>
     */
    public static function sortOptions(): array
    {
        return ['title', '-title', 'published_year', '-published_year'];
    }

    /**
     * The filters the page should echo back to the user interface.
     *
     * @return array{search: ?string, category: ?int, available: ?bool, sort: ?string}
     */
    public function filters(): array
    {
        return [
            'search' => $this->validated('search'),
            'category' => $this->filled('category') ? (int) $this->validated('category') : null,
            'available' => $this->filled('available') ? $this->boolean('available') : null,
            'sort' => $this->validated('sort'),
        ];
    }
}
