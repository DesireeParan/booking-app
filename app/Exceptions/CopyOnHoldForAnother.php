<?php

namespace App\Exceptions;

use App\Models\User;

class CopyOnHoldForAnother extends BorrowingRefused
{
    public static function forMember(User $member): self
    {
        return new self(self::translateFor($member, 'This copy is being held for another member.'));
    }

    public function field(): string
    {
        return 'barcode';
    }
}
