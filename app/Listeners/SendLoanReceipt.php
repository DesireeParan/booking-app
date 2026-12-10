<?php

namespace App\Listeners;

use App\Events\BookBorrowed;
use App\Notifications\LoanReceiptNotification;

/**
 * Emails the borrower their due date.
 */
class SendLoanReceipt
{
    public function handle(BookBorrowed $event): void
    {
        $event->loan->user->notify(
            new LoanReceiptNotification($event->loan)
        );
    }
}
