<?php

use App\Http\Controllers\Integrations\PublicIntegrationController;
use Illuminate\Support\Facades\Route;

Route::prefix('public-integrations')->middleware('throttle:public-integrations')->group(function (): void {
    Route::get('zarc/catalog', [PublicIntegrationController::class, 'zarcCatalog']);
    Route::get('sicor/custeio', [PublicIntegrationController::class, 'sicorCusteio']);
});
