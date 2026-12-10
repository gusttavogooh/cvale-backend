<?php

use App\Http\Controllers\InspectionSigningController;
use Illuminate\Support\Facades\Route;

Route::prefix('/proagro/field-inspections/{inspectionId}/documents/{documentId}/signing-preparation')
    ->whereUuid('inspectionId')->whereUuid('documentId')->group(function (): void {
        Route::get('/', [InspectionSigningController::class, 'show'])->name('inspection-signing.show')->middleware('throttle:inspection-signing-read');
        Route::post('/', [InspectionSigningController::class, 'store'])->name('inspection-signing.store')->middleware('throttle:inspection-signing-write');
        Route::patch('/{preparationId}', [InspectionSigningController::class, 'update'])->whereUuid('preparationId')
            ->name('inspection-signing.update')->middleware('throttle:inspection-signing-write');
    });
