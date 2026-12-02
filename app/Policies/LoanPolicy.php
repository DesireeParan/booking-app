<?php

namespace App\Policies;

use App\Models\Loan;
use App\Models\User;

class LoanPolicy
{
    /**
     * A loan is visible to the member who borrowed it and to staff.
     */
    public function view(User $user, Loan $loan): bool
    {
        return $user->id === $loan->user_id || $user->isStaff();
    }

    /**
     * Only the member who borrowed a copy may renew it.
     */
    public function renew(User $user, Loan $loan): bool
    {
        return $user->id === $loan->user_id;
    }

    /**
     * Lending a copy out at the desk is staff work. Check it against the
     * class, `can('checkOut', Loan::class)`, since the loan does not exist yet.
     */
    public function checkOut(User $user): bool
    {
        return $user->isStaff();
    }

    /**
     * Taking a copy back at the desk is staff work.
     */
    public function checkIn(User $user): bool
    {
        return $user->isStaff();
    }
}
