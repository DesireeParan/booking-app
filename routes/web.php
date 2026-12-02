<?php

use App\Http\Controllers\BookController;
use App\Http\Controllers\MyLoanController;
use App\Http\Controllers\MyReservationController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth'])->group(function (): void {
    Route::inertia('/dashboard', 'Dashboard')->name('dashboard');

    Route::get('/books', [BookController::class, 'index'])->name('books.index');
    Route::get('/books/{book}', [BookController::class, 'show'])->name('books.show');

    Route::get('/my/loans', [MyLoanController::class, 'index'])->name('my.loans.index');
    Route::get('/my/reservations', [MyReservationController::class, 'index'])->name('my.reservations.index');
});
