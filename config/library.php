<?php

/*
|--------------------------------------------------------------------------
| Library circulation rules
|--------------------------------------------------------------------------
|
| The numbers behind the borrowing rules. They are recorded, with the reason
| for each, in docs/business-rules.md. Change them here and nowhere else.
|
*/

return [

    /*
    | The library's own clock: the timezone whose calendar decides which day a
    | return falls on, and so how many days late it is.
    |
    | This is deliberately separate from app.timezone, which stays UTC because
    | timestamps are stored in UTC. UTC is right for storing a moment; this is
    | right for the rules a member experiences. Changing app.timezone does not
    | change a fine, and changing this does not change how anything is stored.
    */
    'timezone' => 'Asia/Manila',

    /*
    | The most books a member may have out at once.
    */
    'max_active_loans' => 99,

    /*
    | How many days a member has before a borrowed copy is due back.
    */
    'loan_period_days' => 14,

    /*
    | The fine for each calendar day a copy comes back after its due date.
    | A copy due on Monday and back at any time on Tuesday is 1 day late.
    | Days are counted on the library's own calendar, 'timezone' below.
    */
    'fine_per_day' => 10,

    /*
    | The FALLBACK cap on a late fine, used only for a book whose own
    | books.replacement_cost is null. It is not a global cap: a book with its
    | own replacement_cost is always capped at that price instead, whether it
    | is higher or lower than this. A fine never exceeds the price of
    | replacing the book.
    */
    'default_replacement_cost' => 500,

    /*
    | How many days a copy is kept at the desk for the member whose
    | reservation became ready, before the hold lapses.
    */
    'hold_days' => 3,

    /*
    | The most live reservations (waiting or ready) a member may hold at once.
    |
    | Set to match max_active_loans, 3: a reservation is a claim on a future
    | loan, so letting a member queue for more books than they could ever have
    | out at the same time only lets them hold up queues they cannot clear.
    | Reservations that are finished (fulfilled, expired, cancelled) do not
    | count, so this limits what a member is holding, not what they have ever
    | reserved. See docs/business-rules.md.
    */
    'max_reservations' => 3,

    /*
    | How many times one loan may be renewed. The limit is read by RenewLoan
    | and nowhere else: the can_renew flag on the loans page asks that action
    | rather than carrying a copy of this number.
    */
    'max_renewals' => 1,

    /*
    | How many days a renewal adds. They are added to the loan's CURRENT due
    | date, not to the day the member asked; see docs/business-rules.md.
    */
    'renewal_days' => 7,

    /*
    | How many days before a loan falls due the member is reminded.
    |
    | One day. The reminder's only job is to be actionable, and a member told
    | on Monday that a book is due Tuesday can still walk in on Tuesday. Told
    | a week ahead they would file it and forget it; told on the day itself
    | the reminder arrives at the same time as the deadline and saves nobody a
    | fine. Counted on the library's own calendar, 'timezone' above — the same
    | calendar an overdue loan and a late fine are counted on, so a member is
    | never reminded on a different day from the one they are judged by.
    */
    'reminder_days_before' => 1,

    /*
    | How many days apart repeated overdue notices are sent.
    |
    | Three days: a member is told the day a loan goes overdue, then every
    | third day it is still out. Why repeated rather than a single notice, and
    | why three, is in docs/business-rules.md, "Overdue notices".
    */
    'overdue_notice_interval_days' => 3,

];
