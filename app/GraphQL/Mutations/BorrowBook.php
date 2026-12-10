<?php

namespace App\GraphQL\Mutations;

use App\Actions\BorrowBook as BorrowBookAction;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\User;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class BorrowBook
{
    public function __construct(private BorrowBookAction $borrowBook) {}

    /**
     * Lend a copy to a member by handing both to the BorrowBook action.
     *
     * No borrowing rule is checked here. Refusals surface as BorrowingRefused
     * exceptions, which are client safe, so the caller reads the reason in the
     * GraphQL error message.
     *
     * @param  array{copyId: string, memberId: string}  $args
     */
    public function __invoke(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo,
    ): Loan {
        $copy = BookCopy::query()->findOrFail($args['copyId']);
        $member = User::query()->findOrFail($args['memberId']);

        return $this->borrowBook->handle($member, $copy);
    }
}
