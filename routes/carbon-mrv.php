<?php

use App\Http\Controllers\CarbonMrvController;
use Illuminate\Support\Facades\Route;

Route::prefix('/proagro/carbon-mrv')->name('carbon-mrv.')->group(function (): void {
    Route::get('/context', [CarbonMrvController::class, 'context'])->name('context')->middleware('throttle:30,1,carbon-mrv-read');
    Route::get('/', [CarbonMrvController::class, 'index'])->name('index')->middleware('throttle:30,1,carbon-mrv-read');
    Route::post('/', [CarbonMrvController::class, 'store'])->name('store')->middleware('throttle:6,1,carbon-mrv-write');
    Route::get('/{dossierId}', [CarbonMrvController::class, 'show'])->whereUuid('dossierId')->name('show')->middleware('throttle:30,1,carbon-mrv-read');
});
