<?php

namespace App\Http\Controllers;

use App\Actions\ReserveBook;
use App\Exceptions\ReservationRefused;
use App\Models\Book;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ReservationController extends Controller
{
    /**
     * Put the member making the request in the queue for a book.
     *
     * The controller finds nobody and decides nothing: the member is the
     * authenticated user, so no request value can place a reservation for
     * somebody else, and every rule lives in ReserveBook. A refusal comes
     * back as a validation error on `book`, so the reason reaches the page
     * like any other mistake.
     *
     * @throws ValidationException
     */
    public function store(Request $request, Book $book, ReserveBook $reserveBook): RedirectResponse
    {
        try {
            $reserveBook->handle($request->user(), $book);
        } catch (ReservationRefused $refusal) {
            throw ValidationException::withMessages([
                'book' => $refusal->getMessage(),
            ]);
        }

        return back()->with('success', __('Book reserved.'));
    }
}
