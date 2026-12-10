<?php

namespace App\Exceptions;

use App\Models\User;

class BorrowLimitReached extends BorrowingRefused
{
    public static function forMember(User $member, int $limit): self
    {
        return new self(self::translateFor(
            $member,
            'You already have :limit books on loan. Please return one before borrowing another.',
            ['limit' => $limit],
        ));
    }

    public function field(): string
    {
        return 'member_id';
    }
}
