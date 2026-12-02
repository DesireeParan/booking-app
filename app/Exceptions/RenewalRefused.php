<?php

namespace App\Exceptions;

use App\Models\User;
use GraphQL\Error\ClientAware;
use RuntimeException;

/**
 * A renewal rule said no.
 *
 * Every refusal from RenewLoan extends this, so the member's page, the desk
 * and the GraphQL mutation can catch one type. The message is written in the
 * language of whoever asked, the actor, because they are the one reading it,
 * and it is worded so it reads correctly whether that is the member or a
 * librarian acting for them. It is safe to show to the client: it carries only
 * the reason.
 */
abstract class RenewalRefused extends RuntimeException implements ClientAware
{
    public function isClientSafe(): bool
    {
        return true;
    }

    /**
     * Translate a message key into the actor's saved language.
     *
     * @param  array<string, string|int>  $replace
     */
    protected static function translateFor(User $actor, string $key, array $replace = []): string
    {
        return __($key, $replace, $actor->preferredLocale());
    }
}
