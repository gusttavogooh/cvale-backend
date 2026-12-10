<?php

use App\Http\Controllers\RetentionPreviewController;
use Illuminate\Support\Facades\Route;

Route::get('/superadmin/retention-preview', RetentionPreviewController::class)
    ->middleware('throttle:retention-preview');
