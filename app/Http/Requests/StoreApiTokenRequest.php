<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreApiTokenRequest extends FormRequest
{
    /**
     * Any signed-in member may issue tokens for themselves. The route is
     * behind the auth middleware, and the token is always created on the
     * member making the request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * A name is required so a member can tell their tokens apart.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
        ];
    }
}
