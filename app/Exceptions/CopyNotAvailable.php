<?php

namespace App\Exceptions;

use App\Models\User;

class CopyNotAvailable extends BorrowingRefused
{
    public static function forMember(User $member): self
    {
        return new self(self::translateFor($member, 'This copy is not available to borrow.'));
    }

    public function field(): string
    {
        return 'barcode';
    }
}
