<?php

namespace App\Http\Controllers;

use App\Enums\ReservationStatus;
use App\Http\Resources\LoanResource;
use App\Http\Resources\ReservationResource;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * How many rows each of the dashboard's two short lists carries.
     *
     * The dashboard is a summary, not a third list page: it shows the few
     * things that might need acting on today and sends the member to
     * /my/loans or /my/reservations for the rest.
     */
    private const PREVIEW_ROWS = 3;

    /**
     * The member's own standing: what is out, what is late, what is waiting.
     *
     * Every query starts at the authenticated user's own relation, so no
     * request value takes any part in deciding whose rows are loaded — the
     * same rule /my/loans and /my/reservations are built on.
     *
     * The counts are taken from the database rather than from the previewed
     * rows, because a member with twelve loans must be told twelve and not
     * the three this page happens to show.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        // The loans worth putting in front of the member: still out, soonest
        // due first, so what is overdue or nearly due leads.
        $activeLoans = $user->loans()
            ->whereNull('returned_at')
            ->with(['bookCopy.book.authors', 'fine'])
            ->orderBy('due_at')
            ->orderBy('id')
            ->limit(self::PREVIEW_ROWS)
            ->get();

        // Ready before waiting, because only a ready hold has a deadline.
        $liveReservations = $user->reservations()
            ->withQueuePosition()
            ->whereIn('status', [ReservationStatus::Ready, ReservationStatus::Waiting])
            ->with(['book.category'])
            ->orderByRaw('case when status = ? then 0 else 1 end', [ReservationStatus::Ready->value])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::PREVIEW_ROWS)
            ->get();

        return Inertia::render('Dashboard', [
            'loans' => LoanResource::collection($activeLoans),
            'reservations' => ReservationResource::collection($liveReservations),
            'summary' => [
                'on_loan' => $user->loans()->whereNull('returned_at')->count(),
                'overdue' => $user->loans()->overdue()->count(),
                'ready' => $user->reservations()
                    ->where('status', ReservationStatus::Ready)
                    ->count(),
                'waiting' => $user->reservations()
                    ->where('status', ReservationStatus::Waiting)
                    ->count(),
                // What the member actually owes: unpaid fines only.
                'fines_owed' => (string) $user->fines()
                    ->whereNull('paid_at')
                    ->sum('amount'),
            ],
        ]);
    }
}
