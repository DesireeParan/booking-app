<?php

namespace App\Http\Resources;

use App\Models\Book;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The shape a guest sees for a book in the catalogue list.
 *
 * This class exists so the public shape is a closed set rather than a set of
 * conditions. It does not extend BookResource and it holds no branches: a
 * field a guest must not see cannot appear here, because there is no code
 * here that emits one. Availability is given as counts only.
 *
 * @mixin Book
 */
class PublicBookResource extends JsonResource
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
