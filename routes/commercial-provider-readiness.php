<?php

use App\Http\Controllers\CommercialProviderReadinessController;
use App\Http\Middleware\EnsureAccountReady;
use App\Http\Middleware\EnsureExpectedSessionUser;
use Illuminate\Support\Facades\Route;

Route::get('/superadmin/commercial-provider-readiness', CommercialProviderReadinessController::class)
    ->middleware(['auth:sanctum', EnsureExpectedSessionUser::class, EnsureAccountReady::class])
    ->name('commercial-provider-readiness.show');
