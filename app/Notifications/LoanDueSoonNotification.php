<?php

namespace App\Notifications;

use App\Models\Loan;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Reminds a member that a book of theirs falls due shortly.
 *
 * Sent once per loan, by App\Console\Commands\SendDueReminders, the day
 * before the due date on the library's clock. Its whole purpose is to be
 * actionable: it names the day the book has to be back and offers the one
 * thing a member can do from their phone about it, which is renew.
 *
 * It deliberately does not say what the fine would be. Nothing is owed yet,
 * and a reminder that leads with a threat reads as a demand rather than a
 * courtesy. The money appears in OverdueNoticeNotification, where it is real.
 *
 * ## Why this one does NOT release its claim
 *
 * ReservationReadyNotification and OverdueNoticeNotification both hand their
 * claim back when the send fails for good (Concerns\ReleasesItsClaim). This
 * one does not, and the difference is what a failed send actually costs the
 * member.
 *
 * Nothing runs down against a member who misses this. No clock, no queue
 * place, no money: the book is not even due yet, and they still have the
 * whole of the next day to act. Compare the ready-to-collect message, where
 * silence costs them the copy and their place in the queue, and the overdue
 * notice, where silence costs them ten pesos a day.
 *
 * Releasing would also achieve almost nothing mechanically. The command runs
 * once a day and selects loans due *tomorrow*; by the next run this loan is
 * due **today** and no longer matches, so a released claim would simply never
 * be picked up. The only way to make a retry meaningful would be to widen the
 * window, which would mean reminding every member on the morning their book
 * is due — a message that arrives at the same time as the deadline, which is
 * the thing `library.reminder_days_before` exists to avoid.
 *
 * So the claim stands, and a reminder that fails for good is a reminder that
 * member does not get. It is recorded in failed_jobs like any other, where an
 * operator can see it and retry it by hand if they judge it worth it.
 */
class LoanDueSoonNotification extends Notification implements ShouldQueue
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
            ->subject(__('Your library book is due soon'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('":title" is due back by the end of :date.', [
                'title' => $this->title(),
                'date' => $this->dueBy(),
            ]))
            ->line(__('Copy barcode: :barcode', ['barcode' => $this->barcode()]))
            ->line(__('If you need longer with it, you may be able to renew it from your loans page.'))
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
     * The due date on the library's clock, for the reason given on
     * LoanReceiptNotification: a member told a different day from the one
     * their fine is counted against has been misled.
     */
    private function dueBy(): string
    {
        return $this->loan->due_at
            ->setTimezone(config('library.timezone'))
            ->isoFormat('LL');
    }
}
