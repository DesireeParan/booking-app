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
    | The most books a member may have out at once.
    */
    'max_active_loans' => 3,

    /*
    | How many days a member has before a borrowed copy is due back.
    */
    'loan_period_days' => 14,

];
