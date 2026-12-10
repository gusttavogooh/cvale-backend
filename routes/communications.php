<?php

use App\Http\Controllers\Communications\InviteController;
use App\Http\Controllers\Communications\ProviderController;
use App\Http\Controllers\Communications\SendController;
use App\Http\Controllers\Communications\StateController;
use App\Http\Controllers\Communications\TemplateController;
use Illuminate\Support\Facades\Route;

// Require inside the existing auth:sanctum / expected-user / account-ready group in api.php.
// The session determines the workspace; tenant and role on invitations are descriptive, not access grants.
// POST invites persists and sends once: consumers must not call /send beforehand.
// registrationUrl points to the existing portal; linkToken is null (no external acceptance callback).
Route::middleware('can:manage-users')->group(function (): void {
    Route::get('/communications/providers', [ProviderController::class, 'index'])->name('communications.providers');
    Route::put('/communications/providers', [ProviderController::class, 'update']);
    Route::get('/communications/state', StateController::class)->name('communications.state');
    Route::post('/communications/send', SendController::class)->middleware('throttle:10,1');
    Route::post('/communications/templates', [TemplateController::class, 'store']);
    Route::delete('/communications/templates/{id}', [TemplateController::class, 'destroy'])
        ->where('id', '[A-Za-z0-9][A-Za-z0-9._:-]{0,99}');
    Route::get('/communications/invites', [InviteController::class, 'index']);
    Route::post('/communications/invites', [InviteController::class, 'store'])->middleware('throttle:10,1');
    Route::patch('/communications/invites/{id}', [InviteController::class, 'update'])
        ->whereUuid('id')->middleware('throttle:10,1');
});
