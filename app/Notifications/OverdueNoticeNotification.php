<?php

namespace App\Notifications;

use App\Actions\CalculateLateFine;
use App\Models\Loan;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Tells a member a book of theirs is overdue, and what it has cost so far.
 *
 * Sent by App\Console\Commands\SendOverdueNotices: once the day a loan goes
 * overdue, then every `library.overdue_notice_interval_days` it stays out.
 * Why it repeats is argued in docs/business-rules.md, "Overdue notices".
 *
 * **The fine is asked of CalculateLateFine, never worked out here.** The sum
 * in this email is the sum the member will be charged at the desk because it
 * is produced by the same code that charges it (ReturnBook calls that action
 * too). A second implementation here — days times rate, with its own idea of
 * which calendar and its own cap — is exactly how an email comes to quote a
 * figure the till then disagrees with, and the member is standing there with
 * the email in their hand.
 *
 * The figure is "so far": it is the fine as at the moment this is sent, and
 * it grows for as long as the book is out. The message says so, because a
 * member who reads a running total as a final bill will be surprised twice.
 */
class OverdueNoticeNotification extends Notification implements ShouldQueue
{
    use Concerns\ReleasesItsClaim, Concerns\RetriesQuietly, Queueable;

    public function __construct(public Loan $loan) {}

    /**
     * The "last notice sent" clock, claimed by SendOverdueNotices before this
     * was queued.
     *
     * Released when the send fails for good, so that **tomorrow's run sends
     * it again** rather than waiting out the full interval from a notice that
     * never arrived. This is a message about money that is still accruing: a
     * member who does not hear keeps paying, so a failed send should cost
     * them a day, not three.
     *
     * Only while the book is still out. A loan returned since the notice was
     * queued has nothing to chase, and clearing its column would arm a
     * notice about a book already back on the shelf.
     *
     * @return array{0: string, 1: string, 2: int|string}|null
     */
    protected function claimToRelease(): ?array
    {
        $key = $this->loan->getKey();

        if ($key === null) {
            return null;
        }

        return ['loans', 'overdue_notice_sent_at', $key];
    }

    /**
     * @return array<string, mixed>
     */
    protected function releaseOnlyWhere(): array
    {
        return ['returned_at' => null];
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
            ->subject(__('Your library book is overdue'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('":title" was due back by the end of :date and is now :days day(s) overdue.', [
                'title' => $this->title(),
                'date' => $this->dueBy(),
                'days' => $this->daysOverdue(),
            ]))
            ->line(__('Copy barcode: :barcode', ['barcode' => $this->barcode()]))
            ->line(__('The fine so far is :amount. It grows by :rate for each further day until the book is returned.', [
                'amount' => $this->formattedFine(),
                'rate' => $this->formattedDailyRate(),
            ]))
            ->line(__('Please return it to the library desk. An overdue book also stops you borrowing or reserving anything else.'))
            ->action(__('See your loans'), route('my.loans.index'));
    }

    /**
     * The parts a future in-app page needs. `fine_so_far` is stored as the
     * number it was when the notice was sent, not re-derived at render time:
     * the row is a record of what the member was told, and telling them a
     * different figure later when they open the page would defeat the point
     * of having sent it.
     *
     * @return array{loan_id: int, book_copy_id: int, title: string, barcode: string|null, due_at: string, days_overdue: int, fine_so_far: float}
     */
    public function toArray(User $notifiable): array
    {
        return [
            'loan_id' => $this->loan->getKey(),
            'book_copy_id' => $this->loan->book_copy_id,
            'title' => $this->title(),
            'barcode' => $this->barcode(),
            'due_at' => $this->loan->due_at->toIso8601String(),
            'days_overdue' => $this->daysOverdue(),
            'fine_so_far' => $this->fineSoFar(),
        ];
    }

    /**
     * What the member owes if the book came back right now.
     *
     * Delegated whole to CalculateLateFine, which applies the daily rate, the
     * library calendar and the replacement-cost cap. The cap matters here:
     * a book two years overdue does not accrue an unbounded fine, so a notice
     * for one quotes the capped figure rather than an impossible one.
     *
     * A loan with no book behind it (a copy whose book row has gone) cannot be
     * priced, so it is reported as zero rather than crashing the notice. The
     * command never sends one of these in practice; this is here so that a bad
     * row costs one wrong figure rather than a failed job.
     */
    private function fineSoFar(): float
    {
        $book = $this->loan->bookCopy?->book;

        if ($book === null) {
            return 0.0;
        }

        return app(CalculateLateFine::class)->handle($this->loan->due_at, Carbon::now(), $book);
    }

    /**
     * How many days late, asked of the loan rather than counted here, so this
     * and the fine cannot disagree about which day it is.
     */
    private function daysOverdue(): int
    {
        return $this->loan->daysOverdue();
    }

    private function formattedFine(): string
    {
        return $this->money($this->fineSoFar());
    }

    private function formattedDailyRate(): string
    {
        return $this->money((float) config('library.fine_per_day'));
    }

    /**
     * An amount written the way the library writes money elsewhere: peso sign,
     * two decimal places.
     */
    private function money(float $amount): string
    {
        return '₱'.number_format($amount, 2);
    }

    private function title(): string
    {
        return (string) $this->loan->bookCopy?->book?->title;
    }

    private function barcode(): ?string
    {
        return $this->loan->bookCopy?->barcode;
    }

    private function dueBy(): string
    {
        return $this->loan->due_at
            ->setTimezone(config('library.timezone'))
            ->isoFormat('LL');
    }
}
