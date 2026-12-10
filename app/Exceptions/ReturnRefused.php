<?php

namespace App\Exceptions;

use App\Models\User;
use GraphQL\Error\ClientAware;
use RuntimeException;

/**
 * A returning rule said no.
 *
 * The counterpart of BorrowingRefused, for ReturnBook. The message is written
 * in the language of the staff member at the desk, because they are the one
 * reading it. It is safe to show to the client: it carries only the reason.
 */
abstract class ReturnRefused extends RuntimeException implements ClientAware
{
    public function isClientSafe(): bool
    {
        return true;
    }

    /**
     * Translate a message key into the staff member's saved language.
     *
     * @param  array<string, string|int>  $replace
     */
    protected static function translateFor(User $staff, string $key, array $replace = []): string
    {
        return __($key, $replace, $staff->preferredLocale());
    }
}
