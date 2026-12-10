<?php

use App\Http\Controllers\SatelliteYieldValidationController;
use Illuminate\Support\Facades\Route;

Route::prefix('/proagro/satellite-yield-validation')->name('satellite-yield-validation.')->group(function (): void {
    Route::get('/context', [SatelliteYieldValidationController::class, 'context'])->name('context')->middleware('throttle:20,1,satellite-yield-validation-context:');
    Route::get('/', [SatelliteYieldValidationController::class, 'index'])->name('index')->middleware('throttle:30,1,satellite-yield-validation-index:');
    Route::post('/', [SatelliteYieldValidationController::class, 'store'])->name('store')->middleware('throttle:10,1,satellite-yield-validation-write:');
    Route::get('/{dossierId}', [SatelliteYieldValidationController::class, 'show'])->name('show')->whereUuid('dossierId')->middleware('throttle:20,1,satellite-yield-validation-detail:');
});
