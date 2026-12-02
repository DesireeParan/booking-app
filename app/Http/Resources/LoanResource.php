<?php

namespace App\Http\Resources;

use App\Models\Author;
use App\Models\Fine;
use App\Models\Loan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the member's own loans, with everything the page has to show about
 * it already worked out. Overdue-ness, the number of days late and whether a
 * renew button should appear are decided here, so no client has to re-derive
 * them and risk disagreeing with the server.
 *
 * @mixin Loan
 */
class LoanResource extends JsonResource
{
    /**
     * How many times a loan may be renewed. A display-only limit for now; the
     * rule that actually governs renewals arrives in Phase 2.
     */
    private const RENEWAL_LIMIT = 1;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isOverdue = $this->isOverdue();

        return [
            'id' => $this->id,
            'title' => $this->whenLoaded('bookCopy', fn (): ?string => $this->bookCopy->book?->title),
            'authors' => $this->whenLoaded('bookCopy', fn (): array => $this->bookCopy->book?->authors
                ->map(fn (Author $author): string => $author->name)
                ->values()
                ->all() ?? []),
            'barcode' => $this->whenLoaded('bookCopy', fn (): string => $this->bookCopy->barcode),
            'borrowed_at' => $this->borrowed_at->toIso8601String(),
            'due_at' => $this->due_at->toIso8601String(),
            'returned_at' => $this->returned_at?->toIso8601String(),
            'renewals' => $this->renewals,
            'is_overdue' => $isOverdue,
            'days_overdue' => $isOverdue ? $this->daysOverdue() : 0,
            'can_renew' => $this->renewals < self::RENEWAL_LIMIT && ! $isOverdue,
            'fine' => $this->whenLoaded('fine', fn (): ?array => $this->fine instanceof Fine ? [
                'amount' => (string) $this->fine->amount,
                'paid' => $this->fine->paid_at !== null,
            ] : null),
        ];
    }

    /**
     * Whether the copy is still out and the due date has already passed.
     */
    private function isOverdue(): bool
    {
        return $this->returned_at === null && $this->due_at->isPast();
    }

    /**
     * Whole days between the due date and now, for a loan that is overdue.
     */
    private function daysOverdue(): int
    {
        return (int) $this->due_at->diffInDays(now(), absolute: true);
    }
}
