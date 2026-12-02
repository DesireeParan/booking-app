<?php

namespace App\Exceptions;

use App\Models\User;

class MemberHasOverdueLoan extends BorrowingRefused
{
    public static function forMember(User $member): self
    {
        return new self(self::translateFor(
            $member,
            'You have an overdue book. Please return it before borrowing another.',
        ));
    }

    public function field(): string
    {
        return 'member_id';
    }
}
