<?php

namespace App\Exceptions;

use App\Models\User;

class MemberHasUnpaidFine extends BorrowingRefused
{
    public static function forMember(User $member): self
    {
        return new self(self::translateFor(
            $member,
            'You have an unpaid fine. Please pay it before borrowing another book.',
        ));
    }

    public function field(): string
    {
        return 'member_id';
    }
}
