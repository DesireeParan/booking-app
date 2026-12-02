<?php

namespace App\GraphQL\Queries;

use App\Models\Reservation;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class MyReservations
{
    /**
     * The reservations belonging to the authenticated member.
     *
     * Built from the context's own user for the same reason as MyLoans, and
     * numbered by the same single-subquery scope the controller uses.
     *
     * @param  array{}  $args
     * @return HasMany<Reservation, User>
     */
    public function __invoke(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo,
    ): HasMany {
        $user = $context->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user
            ->reservations()
            ->withQueuePosition()
            ->with(['book.category'])
            ->orderByDesc('created_at');
    }
}
