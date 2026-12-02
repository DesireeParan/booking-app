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
    'max_active_loans' => 3,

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

];
