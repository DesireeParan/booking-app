<?php

namespace App\GraphQL\Mutations;

use App\Actions\RenewLoan as RenewLoanAction;
use App\GraphQL\ActingUser;
use App\Models\Loan;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class RenewLoan
{
    public function __construct(private RenewLoanAction $renewLoan) {}

    /**
     * Renew a loan by handing it and the member to the RenewLoan action.
     *
     * No renewing rule is checked here, and neither is ownership: @canFind on
     * the field has already run the policy against this very loan. Refusals
     * surface as RenewalRefused exceptions, which are client safe, so the
     * caller reads the reason in the GraphQL error message.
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

        return $this->renewLoan->handle($loan, ActingUser::from($context));
    }
}
