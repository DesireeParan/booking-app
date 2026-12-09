<?php

namespace App\Http\Resources;

use App\Models\Book;
use Illuminate\Http\Request;

/**
 * The shape a guest sees on a book's own page.
 *
 * It adds the descriptive fields a guest may read to the list shape, and
 * nothing else. There is deliberately no `copies` key: the list of physical
 * copies carries barcodes, so it belongs to staff. A guest judges
 * availability from the counts inherited from PublicBookResource.
 *
 * @mixin Book
 */
class PublicBookDetailResource extends PublicBookResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'description' => $this->translated('description'),
            'isbn' => $this->isbn,
            'published_year' => $this->published_year,
            'cover_path' => $this->cover_path,
        ];
    }
}
