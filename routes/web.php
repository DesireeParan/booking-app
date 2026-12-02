<?php

use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\BookController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\MyLoanController;
use App\Http\Controllers\MyReservationController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth'])->group(function (): void {
    Route::inertia('/dashboard', 'Dashboard')->name('dashboard');

    Route::get('/books', [BookController::class, 'index'])->name('books.index');
    Route::get('/books/{book}', [BookController::class, 'show'])->where('book', '[0-9]{1,18}')->name('books.show');

    Route::get('/settings/tokens', [ApiTokenController::class, 'index'])->name('settings.tokens.index');
    Route::post('/settings/tokens', [ApiTokenController::class, 'store'])->name('settings.tokens.store');
    Route::delete('/settings/tokens/{token}', [ApiTokenController::class, 'destroy'])->where('token', '[0-9]{1,18}')->name('settings.tokens.destroy');

    Route::get('/my/loans', [MyLoanController::class, 'index'])->name('my.loans.index');
    Route::get('/my/reservations', [MyReservationController::class, 'index'])->name('my.reservations.index');

    Route::middleware(['role:librarian,admin'])->prefix('desk')->name('desk.')->group(function (): void {
        Route::inertia('/check-out', 'desk/CheckOut')->name('check-out');
        Route::post('/loans', [LoanController::class, 'store'])->name('loans.store');

        Route::inertia('/return', 'desk/Return')->name('return');
        Route::post('/loans/{loan}/return', [LoanController::class, 'returnBook'])->where('loan', '[0-9]{1,18}')->name('loans.return');
    });
});
