<?php

use App\Http\Controllers\RestrictedWeatherController;
use App\Http\Middleware\EnsureAccountReady;
use App\Http\Middleware\EnsureExpectedSessionUser;
use Illuminate\Support\Facades\Route;

// Mount this file from the API route group; GET never contacts either provider.
Route::prefix('restricted-weather')->name('restricted-weather.')
    ->middleware(['auth:sanctum', EnsureExpectedSessionUser::class, EnsureAccountReady::class, 'throttle:public-integrations'])
    ->group(function (): void {
        Route::get('/', [RestrictedWeatherController::class, 'show'])->name('access');
        Route::post('/cemaden/stations', [RestrictedWeatherController::class, 'cemadenStations'])
            ->middleware('throttle:3,1')->name('cemaden-stations');
    });
