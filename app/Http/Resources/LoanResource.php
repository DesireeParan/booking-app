<?php

namespace App\Http\Resources;

use App\Actions\RenewLoan;
use App\Models\Author;
use App\Models\Fine;
use App\Models\Loan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the member's own loans, with everything the page has to show about
 * it already worked out, so no client has to re-derive it and risk disagreeing
 * with the server. Nothing here decides a rule of its own: whether the loan is
 * overdue is whatever Loan::isOverdue() says, and whether it can be renewed is
 * whatever RenewLoan::refusalFor() says.
 *
 * @mixin Loan
 */
class LoanResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isOverdue = $this->resource->isOverdue();
        $renewalRefusal = app(RenewLoan::class)->refusalFor($this->resource, $request->user());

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
            'days_overdue' => $isOverdue ? $this->resource->daysOverdue() : 0,
            'can_renew' => $renewalRefusal === null,
            'renewal_refusal' => $renewalRefusal?->getMessage(),
            'fine' => $this->whenLoaded('fine', fn (): ?array => $this->fine instanceof Fine ? [
                'amount' => (string) $this->fine->amount,
                'paid' => $this->fine->paid_at !== null,
            ] : null),
        ];
    }
}
