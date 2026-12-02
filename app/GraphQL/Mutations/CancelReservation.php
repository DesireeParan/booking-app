<?php

namespace App\GraphQL\Mutations;

use App\Actions\CancelReservation as CancelReservationAction;
use App\GraphQL\ActingUser;
use App\Models\Reservation;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class CancelReservation
{
    public function __construct(private CancelReservationAction $cancelReservation) {}

    /**
     * Cancel a reservation by handing it and the actor to the CancelReservation action.
     *
     * No rule is checked here, and neither is ownership: @canFind on the field
     * has already run ReservationPolicy::cancel against this very reservation.
     * Refusals surface as ReservationRefused exceptions, which are client
     * safe, so the caller reads the reason in the GraphQL error message.
     *
     * The cancelled reservation is returned so the caller can see its new
     * status; it is re-read because the action updates the row, not the model
     * passed in.
     *
     * @param  array{reservationId: string}  $args
     */
    public function __invoke(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo,
    ): Reservation {
        $reservation = Reservation::query()->findOrFail($args['reservationId']);

        $this->cancelReservation->handle($reservation, ActingUser::from($context));

        return $reservation->refresh();
    }
}
