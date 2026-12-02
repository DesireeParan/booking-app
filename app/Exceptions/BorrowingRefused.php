<?php

namespace App\Exceptions;

use App\Models\User;
use GraphQL\Error\ClientAware;
use RuntimeException;

/**
 * A borrowing rule said no.
 *
 * Every refusal from BorrowBook extends this, so the desk controller and the
 * GraphQL mutation can catch one type. The message is written in the member's
 * own language, because the member is who the rule is speaking to. It is safe
 * to show to the client: it carries no internals, only the reason.
 */
abstract class BorrowingRefused extends RuntimeException implements ClientAware
{
    /**
     * Which field of the check-out form this refusal belongs to.
     *
     * @return 'barcode'|'member_id'
     */
    abstract public function field(): string;

    public function isClientSafe(): bool
    {
        return true;
    }

    /**
     * Translate a message key into the member's saved language.
     *
     * @param  array<string, string|int>  $replace
     */
    protected static function translateFor(User $member, string $key, array $replace = []): string
    {
        return __($key, $replace, $member->preferredLocale());
    }
}
