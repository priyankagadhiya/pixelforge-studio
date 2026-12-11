<?php

use App\Http\Controllers\CreditController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\GenerationHistoryController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');

    Route::get('generate', [GenerationController::class, 'create'])->name('generations.create');

    Route::get('credits', [CreditController::class, 'index'])->name('credits.index');

    Route::post('credits', [CreditController::class, 'store'])
        ->middleware('throttle:credit-purchases')
        ->name('credits.store');

    Route::get('history', [GenerationHistoryController::class, 'index'])->name('generations.index');

    Route::get('generations/{generation}', [GenerationController::class, 'show'])->name('generations.show');

    Route::get('generations/{generation}/image', [GenerationController::class, 'image'])
        ->name('generations.image');

    Route::post('generations', [GenerationController::class, 'store'])
        ->middleware('throttle:generations')
        ->name('generations.store');
});

require __DIR__.'/settings.php';
