<?php

namespace App\Notifications;

use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a member that the copy they queued for is waiting at the desk.
 *
 * This is the notification the expiry rule depends on. `expires_at` starts
 * counting the moment a reservation is promoted, so until this is delivered
 * the member is losing a hold they were never told about; see
 * docs/business-rules.md, "Holds that are never collected".
 *
 * It is queued, so the member being emailed never slows down the desk and a
 * mail server that is down never fails a return (see
 * App\Notifications\Concerns\RetriesQuietly).
 *
 * Of every message this application sends, this is the one where **never
 * arriving is worse than arriving twice**, and it is the reason
 * Concerns\ReleasesItsClaim exists. The send is claimed in advance so two
 * workers cannot both send it; if the send then fails for good, that claim is
 * handed back, because a member who is not told loses the copy AND their
 * place in the queue while `expires_at` runs down against them. Two emails
 * are an annoyance; silence costs them the book.
 */
class ReservationReadyNotification extends Notification implements ShouldQueue
{
    use Concerns\ReleasesItsClaim, Concerns\RetriesQuietly, Queueable;

    public function __construct(public Reservation $reservation) {}

    /**
     * The hold's "member was told" claim, set by
     * App\Listeners\NotifyMemberOfReadyHold before this was queued.
     *
     * Releasing it lets a later promotion attempt — or an operator retrying
     * the failed job — tell the member after all. It is released only while
     * the reservation is still `ready`: a hold that has since expired or been
     * cancelled has nothing to tell anybody about, and clearing the column on
     * one of those would be rewriting history for a reservation that is
     * finished.
     *
     * @return array{0: string, 1: string, 2: int|string}|null
     */
    protected function claimToRelease(): ?array
    {
        $key = $this->reservation->getKey();

        if ($key === null) {
            return null;
        }

        return ['reservations', 'notified_at', $key];
    }

    /**
     * Only while the hold is still being kept for this member.
     *
     * @return array<string, mixed>
     */
    protected function releaseOnlyWhere(): array
    {
        return ['status' => ReservationStatus::Ready->value];
    }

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
            ->subject(__('Your reserved book is ready to collect'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('":title" is now being kept for you at the library desk.', [
                'title' => $this->title(),
            ]))
            ->line(__('Copy barcode: :barcode', ['barcode' => $this->barcode()]))
            ->line(__('Please collect it by the end of :date. After that it goes to the next member in the queue.', [
                'date' => $this->collectBy(),
            ]))
            ->action(__('See your reservations'), route('my.reservations.index'));
    }

    /**
     * What a future in-app notifications page needs, and nothing it would have
     * to re-query. The strings are left untranslated on purpose: a stored row
     * is read later, possibly after the member has switched language, so the
     * page translates at render time from these parts.
     *
     * @return array{reservation_id: int, book_id: int, title: string, barcode: string|null, expires_at: string|null}
     */
    public function toArray(User $notifiable): array
    {
        return [
            'reservation_id' => $this->reservation->getKey(),
            'book_id' => $this->reservation->book_id,
            'title' => $this->title(),
            'barcode' => $this->barcode(),
            'expires_at' => $this->reservation->expires_at?->toIso8601String(),
        ];
    }

    private function title(): string
    {
        return (string) $this->reservation->book?->title;
    }

    private function barcode(): ?string
    {
        return $this->reservation->copy?->barcode;
    }

    /**
     * The last day the copy is kept, written on the library's clock.
     *
     * `expires_at` is stored in UTC but names a *day* on the library calendar
     * (App\Actions\ExpireHold::hasLapsed()), so showing the member the UTC
     * date would tell some of them the wrong day: a hold stored as 16:30 UTC
     * Thursday is Friday in Manila, and the member would be told to come a day
     * early. The date in the email is therefore the one the rule actually
     * uses.
     */
    private function collectBy(): string
    {
        return $this->reservation->expires_at
            ?->setTimezone(config('library.timezone'))
            ->isoFormat('LL') ?? '';
    }
}
