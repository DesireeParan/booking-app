<?php

namespace App\Notifications;

use App\Models\Loan;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The receipt a member gets when a copy is lent to them.
 *
 * Its job is the due date. A member leaves the desk knowing they have the
 * book; what they do not reliably leave with is the day it has to be back, and
 * that day is what a late fine is charged against.
 */
class LoanReceiptNotification extends Notification implements ShouldQueue
{
    use Concerns\RetriesQuietly, Queueable;

    public function __construct(public Loan $loan) {}

    /**
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('You borrowed a book'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('You borrowed ":title".', ['title' => $this->title()]))
            ->line(__('Copy barcode: :barcode', ['barcode' => $this->barcode()]))
            ->line(__('Please return it by the end of :date.', ['date' => $this->dueBy()]))
            ->action(__('See your loans'), route('my.loans.index'));
    }

    /**
     * @return array{loan_id: int, book_copy_id: int, title: string, barcode: string|null, due_at: string}
     */
    public function toArray(User $notifiable): array
    {
        return [
            'loan_id' => $this->loan->getKey(),
            'book_copy_id' => $this->loan->book_copy_id,
            'title' => $this->title(),
            'barcode' => $this->barcode(),
            'due_at' => $this->loan->due_at->toIso8601String(),
        ];
    }

    private function title(): string
    {
        return (string) $this->loan->bookCopy?->book?->title;
    }

    private function barcode(): ?string
    {
        return $this->loan->bookCopy?->barcode;
    }

    /**
     * The due date on the library's clock.
     *
     * Same reasoning as the collect-by date in ReservationReadyNotification:
     * "overdue" is decided by the library calendar (Loan::isOverdue()), so the
     * date in the email has to be read off that calendar too, or a member
     * whose due date falls near midnight UTC would be told a different day
     * from the one they are actually fined against.
     */
    private function dueBy(): string
    {
        return $this->loan->due_at
            ->setTimezone(config('library.timezone'))
            ->isoFormat('LL');
    }
}
