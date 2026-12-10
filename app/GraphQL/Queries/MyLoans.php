<?php

namespace App\GraphQL\Queries;

use App\Models\Loan;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class MyLoans
{
    /**
     * The loans belonging to the authenticated member.
     *
     * The query is built from the context's own user, exactly as the Inertia
     * controller builds it from $request->user(). The query takes no id
     * argument, so there is no way for a caller to ask for anyone else's
     * loans.
     *
     * @param  array{status?: string|null}  $args
     * @return HasMany<Loan, User>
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
            ->loans()
            ->with(['bookCopy.book.authors', 'fine'])
            ->orderByDesc('borrowed_at');
    }
}
