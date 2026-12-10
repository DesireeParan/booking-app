<?php

use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\BookController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MyLoanController;
use App\Http\Controllers\MyReservationController;
use App\Http\Controllers\ReservationController;
use Illuminate\Support\Facades\Route;

// Public. A guest may browse the catalogue and read a book's page; everything
// that touches an account stays inside the auth group below. The controller
// renders a public page with a public Resource when nobody is signed in.
Route::get('/', [LandingController::class, 'index'])->name('home');
Route::get('/books', [BookController::class, 'index'])->name('books.index');
Route::get('/books/{book}', [BookController::class, 'show'])->where('book', '[0-9]{1,18}')->name('books.show');
Route::inertia('/how-to-join', 'guest/HowToJoin')->name('how-to-join');
Route::inertia('/visit-us', 'guest/VisitUs')->name('visit-us');
Route::post('/locale', LocaleController::class)->name('locale.update');

Route::middleware(['auth'])->group(function (): void {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::post('/books/{book}/reserve', [ReservationController::class, 'store'])->where('book', '[0-9]{1,18}')->name('books.reserve');

    Route::get('/settings/tokens', [ApiTokenController::class, 'index'])->name('settings.tokens.index');
    Route::post('/settings/tokens', [ApiTokenController::class, 'store'])->name('settings.tokens.store');
    Route::delete('/settings/tokens/{token}', [ApiTokenController::class, 'destroy'])->where('token', '[0-9]{1,18}')->name('settings.tokens.destroy');

    Route::get('/my/loans', [MyLoanController::class, 'index'])->name('my.loans.index');
    Route::post('/my/loans/{loan}/renew', [MyLoanController::class, 'renew'])->where('loan', '[0-9]{1,18}')->name('my.loans.renew');
    Route::get('/my/reservations', [MyReservationController::class, 'index'])->name('my.reservations.index');
    Route::delete('/my/reservations/{reservation}', [MyReservationController::class, 'destroy'])->where('reservation', '[0-9]{1,18}')->name('my.reservations.destroy');

    Route::middleware(['role:librarian,admin'])->prefix('desk')->name('desk.')->group(function (): void {
        Route::inertia('/check-out', 'desk/CheckOut')->name('check-out');
        Route::post('/loans', [LoanController::class, 'store'])->name('loans.store');

        Route::inertia('/return', 'desk/Return')->name('return');
        Route::post('/loans/{loan}/return', [LoanController::class, 'returnBook'])->where('loan', '[0-9]{1,18}')->name('loans.return');
        Route::post('/loans/{loan}/renew', [LoanController::class, 'renew'])->where('loan', '[0-9]{1,18}')->name('loans.renew');
    });
});
