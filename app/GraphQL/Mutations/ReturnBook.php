<?php

namespace App\GraphQL\Mutations;

use App\Actions\ReturnBook as ReturnBookAction;
use App\GraphQL\ActingUser;
use App\Models\Loan;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class ReturnBook
{
    public function __construct(private ReturnBookAction $returnBook) {}

    /**
     * Take a copy back by handing the loan and the staff member to the ReturnBook action.
     *
     * No returning rule is checked here. Refusals surface as ReturnRefused
     * exceptions, which are client safe, so the caller reads the reason in the
     * GraphQL error message.
     *
     * @param  array{loanId: string}  $args
     */
    public function __invoke(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo,
    ): Loan {
        $loan = Loan::query()->findOrFail($args['loanId']);

        return $this->returnBook->handle($loan, ActingUser::from($context));
    }
}
