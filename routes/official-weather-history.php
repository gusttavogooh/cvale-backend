<?php

use App\Http\Controllers\OfficialWeatherHistoryController;
use Illuminate\Support\Facades\Route;

Route::get('/official-weather-history', [OfficialWeatherHistoryController::class, 'show'])->middleware('throttle:official-history-read');
Route::post('/official-weather-history', [OfficialWeatherHistoryController::class, 'store'])->middleware('throttle:official-history-write');
