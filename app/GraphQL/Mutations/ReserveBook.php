<?php

namespace App\GraphQL\Mutations;

use App\Actions\ReserveBook as ReserveBookAction;
use App\GraphQL\ActingUser;
use App\Models\Book;
use App\Models\Reservation;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class ReserveBook
{
    public function __construct(private ReserveBookAction $reserveBook) {}

    /**
     * Queue the member for a book by handing it and them to the ReserveBook action.
     *
     * No reserving rule is checked here. The member is the authenticated user,
     * never an argument, so nobody can queue on somebody else's behalf.
     * Refusals surface as ReservationRefused exceptions, which are client
     * safe, so the caller reads the reason in the GraphQL error message.
     *
     * The new reservation is read back through withQueuePosition(), because
     * `queue_position` is a selected column rather than a stored one: the row
     * that create() returns does not carry it, and the field would answer
     * null for a member who has just been given a real place in the queue.
     *
     * The read back uses whereKey()->firstOrFail(), as the actions do, rather
     * than findOrFail(): findOrFail() also accepts a list of keys, so with a
     * `mixed` key like getKey() it is typed to return either one reservation
     * or a collection of them. whereKey() takes the same key and can only
     * answer with a single row, which is what this resolver must return.
     *
     * @param  array{bookId: string}  $args
     */
    public function __invoke(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo,
    ): Reservation {
        $book = Book::query()->findOrFail($args['bookId']);

        $reservation = $this->reserveBook->handle(ActingUser::from($context), $book);

        return Reservation::query()
            ->withQueuePosition()
            ->whereKey($reservation->getKey())
            ->firstOrFail();
    }
}
