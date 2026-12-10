<?php

namespace App\Http\Resources;

use App\Enums\ReservationStatus;
use App\Models\Reservation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the member's own reservations. The queue position is selected by the
 * query that loaded the page, so nothing here triggers another count.
 *
 * @mixin Reservation
 */
class ReservationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->whenLoaded('book', fn (): string => $this->book->title),
            'category' => $this->whenLoaded('book', fn (): ?string => $this->book->category?->translated('name')),
            'status' => $this->status->value,
            'queue_position' => $this->status === ReservationStatus::Waiting
                ? (int) $this->queue_position
                : null,
            'notified_at' => $this->notified_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
        ];
    }
}
