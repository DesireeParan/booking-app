<?php

namespace App\GraphQL;

use App\Models\User;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use RuntimeException;

/**
 * Reads the signed-in member out of a GraphQL context as a User.
 *
 * `GraphQLContext::user()` is typed `Authenticatable|null`, because nothing in
 * its signature knows which fields are guarded. Every mutation that uses this
 * helper carries `@guard` in the schema, so Lighthouse has already rejected an
 * unauthenticated request before the resolver runs and the user cannot be null.
 *
 * This turns that schema-level guarantee into a typed value in one place,
 * rather than each resolver asserting it or passing a possibly-null value into
 * an action that requires a User. If the guarantee is ever broken, by a field
 * losing its `@guard` or a guard returning something else, this throws instead
 * of letting a null or a foreign Authenticatable reach the circulation rules.
 */
final class ActingUser
{
    /**
     * The authenticated member behind a guarded GraphQL field.
     *
     * @throws RuntimeException when the field was not actually guarded.
     */
    public static function from(GraphQLContext $context): User
    {
        $user = $context->user();

        if (! $user instanceof User) {
            throw new RuntimeException(
                'A guarded GraphQL field resolved without an authenticated App\Models\User. Check that the field carries @guard.',
            );
        }

        return $user;
    }
}
