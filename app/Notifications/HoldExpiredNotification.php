<?php

namespace App\Notifications;

use App\Models\Reservation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a member that the copy kept for them was not collected in time and has
 * gone to the next person in the queue.
 *
 * The member is not re-queued — that is the rule, and it is deliberate (see
 * docs/business-rules.md, "Holds that are never collected") — so the one thing
 * this message must do is say how to get back in line, because a member who
 * still wants the book has to ask again themselves.
 *
 * This goes to the member who *lost* the hold. The member who gains the copy
 * is told separately by ReservationReadyNotification.
 */
class HoldExpiredNotification extends Notification implements ShouldQueue
{
    use Concerns\RetriesQuietly, Queueable;

    public function __construct(public Reservation $reservation) {}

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
            ->subject(__('Your hold has lapsed'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('The copy of ":title" we were keeping for you was not collected in time, so it has gone to the next member in the queue.', [
                'title' => $this->title(),
            ]))
            ->line(__('You have not been put back in the queue. If you still want the book, you can reserve it again.'))
            ->action(__('Reserve it again'), $this->bookUrl());
    }

    /**
     * @return array{reservation_id: int, book_id: int, title: string}
     */
    public function toArray(User $notifiable): array
    {
        return [
            'reservation_id' => $this->reservation->getKey(),
            'book_id' => $this->reservation->book_id,
            'title' => $this->title(),
        ];
    }

    private function title(): string
    {
        return (string) $this->reservation->book?->title;
    }

    /**
     * The book's own page, which is where reserving happens.
     *
     * The reservation no longer names a copy by the time this is sent — expiry
     * clears `copy_id` — so there is nothing copy-specific to link to, and the
     * title page is the one place the member can act from anyway.
     */
    private function bookUrl(): string
    {
        return route('books.show', $this->reservation->book_id);
    }
}
