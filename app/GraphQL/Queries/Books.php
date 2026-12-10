<?php

namespace App\GraphQL\Queries;

use App\Models\Book;
use Illuminate\Database\Eloquent\Builder;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class Books
{
    /**
     * The books in the catalogue, narrowed by the optional search term.
     *
     * Searching is Book::search(), the same scope the catalogue page uses, so
     * the two cannot disagree about what a match is and the case-insensitive
     * operator is chosen for the connection in one place.
     *
     * @param  array{search?: string|null}  $args
     * @return Builder<Book>
     */
    public function __invoke(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo,
    ): Builder {
        return Book::query()
            ->when($args['search'] ?? null, fn (Builder $query, string $search) => $query->search($search));
    }
}
