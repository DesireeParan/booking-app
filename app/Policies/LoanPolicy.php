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
     * Only the member who borrowed a copy may renew it from their own account.
     *
     * This is the ability behind the member's page and the GraphQL mutation.
     * Staff acting for a member at the desk use renewForMember() instead, so
     * a librarian cannot reach another member's loan through the member routes.
     */
    public function renew(User $user, Loan $loan): bool
    {
        return $user->id === $loan->user_id;
    }

    /**
     * Staff may renew a member's loan on their behalf at the desk.
     *
     * This decides who may ask. It is not an exemption. Staff are held to
     * every renewal rule, exactly like the member: an overdue loan, one that
     * has used its renewal, a book someone is waiting for or a member with an
     * unpaid fine is refused at the desk too, because RenewLoan has no override
     * and takes no staff flag. A bypass would need its own ability here and a
     * record of who used it and why; neither exists, so there is none.
     */
    public function renewForMember(User $user, Loan $loan): bool
    {
        return $user->isStaff();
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
