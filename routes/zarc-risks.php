<?php

use App\Http\Controllers\ZarcRiskController;
use App\Http\Middleware\EnsureAccountReady;
use App\Http\Middleware\EnsureExpectedSessionUser;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', EnsureExpectedSessionUser::class, EnsureAccountReady::class, 'throttle:zarc-risks'])
    ->prefix('zarc-risks')->name('zarc-risks.')->group(function (): void {
        Route::get('/', [ZarcRiskController::class, 'index'])->name('query');
        Route::get('/snapshots', [ZarcRiskController::class, 'snapshots'])->name('snapshots');
    });
