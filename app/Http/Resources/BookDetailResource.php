<?php

namespace App\Http\Resources;

use App\Models\Book;
use App\Models\BookCopy;
use Illuminate\Http\Request;

/**
 * The full shape used by the catalogue detail page.
 *
 * @mixin Book
 */
class BookDetailResource extends BookResource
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
            'copies' => $this->whenLoaded('copies', fn (): array => $this->copies
                ->map(fn (BookCopy $copy): array => [
                    'id' => $copy->id,
                    'barcode' => $copy->barcode,
                    'status' => $copy->status->value,
                ])
                ->values()
                ->all()),
        ];
    }
}
