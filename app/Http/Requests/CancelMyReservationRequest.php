<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CancelMyReservationRequest extends FormRequest
{
    /**
     * The member who placed the reservation, or staff, may cancel it.
     *
     * Unlike renewing, staff are not kept to a separate ability here: the
     * desk cancels on a member's behalf through this same route, and
     * ReservationPolicy::cancel already allows both.
     */
    public function authorize(): bool
    {
        return $this->user()->can('cancel', $this->route('reservation'));
    }

    /**
     * The reservation comes from the URL, so there is nothing in the body to check.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [];
    }
}
