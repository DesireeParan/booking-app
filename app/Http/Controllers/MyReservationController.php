<?php

namespace App\Http\Controllers;

use App\Actions\CancelReservation;
use App\Enums\ReservationStatus;
use App\Exceptions\ReservationRefused;
use App\Http\Requests\CancelMyReservationRequest;
use App\Http\Requests\IndexMyReservationRequest;
use App\Http\Resources\ReservationResource;
use App\Models\Reservation;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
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

    /**
     * Cancel a reservation: the member's own, or any of them for staff.
     *
     * Whose reservation it is was settled by the form request through
     * ReservationPolicy::cancel. The rules, and giving back a copy that was
     * being held, live in CancelReservation; a refusal comes back as a
     * validation error on `reservation`.
     *
     * @throws ValidationException
     */
    public function destroy(
        CancelMyReservationRequest $request,
        Reservation $reservation,
        CancelReservation $cancelReservation,
    ): RedirectResponse {
        try {
            $cancelReservation->handle($reservation, $request->user());
        } catch (ReservationRefused $refusal) {
            throw ValidationException::withMessages([
                'reservation' => $refusal->getMessage(),
            ]);
        }

        return back()->with('success', __('Reservation cancelled.'));
    }
}
