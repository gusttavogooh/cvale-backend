<?php

use App\Http\Controllers\WeatherOccurrenceAlertController;
use Illuminate\Support\Facades\Route;

Route::prefix('/weather-occurrence-alerts')->group(function (): void {
    Route::get('/', [WeatherOccurrenceAlertController::class, 'index'])->middleware('throttle:weather-occurrences-read');
    Route::post('/reconcile', [WeatherOccurrenceAlertController::class, 'reconcile'])->middleware('throttle:weather-occurrences-write');
    Route::patch('/{id}/review', [WeatherOccurrenceAlertController::class, 'review'])
        ->whereUuid('id')->middleware('throttle:weather-occurrences-write');
});
