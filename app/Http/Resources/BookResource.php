<?php

namespace App\Http\Resources;

use App\Models\Book;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The slim shape used by the catalogue list card.
 *
 * @mixin Book
 */
class BookResource extends JsonResource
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
            'title' => $this->title,
            'category' => $this->whenLoaded('category', fn (): ?string => $this->category->translated('name')),
            'authors' => $this->whenLoaded('authors', fn (): array => $this->authors->pluck('name')->all()),
            'copies_count' => $this->whenCounted('copies'),
            'available_copies_count' => $this->whenCounted('available_copies'),
        ];
    }
}
