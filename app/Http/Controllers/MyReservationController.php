<?php

namespace App\Http\Controllers;

use App\Enums\ReservationStatus;
use App\Http\Requests\IndexMyReservationRequest;
use App\Http\Resources\ReservationResource;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Inertia\Inertia;
use Inertia\Response;

class MyReservationController extends Controller
{
    /**
     * How many reservations fill one page.
     */
    private const PER_PAGE = 10;

    /**
     * The statuses a member is shown unless they ask for everything.
     *
     * @var list<ReservationStatus>
     */
    private const LIVE_STATUSES = [
        ReservationStatus::Waiting,
        ReservationStatus::Ready,
    ];

    /**
     * Show the reservations belonging to the member making the request.
     *
     * As with loans, the query starts at the authenticated user's relation,
     * so no request value can widen it to somebody else's reservations.
     */
    public function index(IndexMyReservationRequest $request): Response
    {
        $filters = $request->filters();

        $reservations = $request->user()
            ->reservations()
            ->withQueuePosition()
            ->with(['book.category'])
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query
                ->whereIn('status', self::LIVE_STATUSES))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('my/Reservations', [
            'reservations' => ReservationResource::collection($reservations),
            'filters' => $filters,
        ]);
    }
}
