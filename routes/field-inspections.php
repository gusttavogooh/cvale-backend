<?php

use App\Http\Controllers\FieldInspectionController;
use Illuminate\Support\Facades\Route;

Route::prefix('/proagro/field-inspections')->group(function (): void {
    Route::get('/context', [FieldInspectionController::class, 'context'])->middleware('throttle:field-inspections-read');
    Route::get('/', [FieldInspectionController::class, 'index'])->middleware('throttle:field-inspections-read');
    Route::post('/', [FieldInspectionController::class, 'store'])->middleware('throttle:field-inspections-write');
    Route::get('/{inspectionId}', [FieldInspectionController::class, 'show'])->whereUuid('inspectionId')->middleware('throttle:field-inspections-read');
    Route::post('/{inspectionId}/pdf', [FieldInspectionController::class, 'pdf'])->whereUuid('inspectionId')->middleware('throttle:field-inspections-pdf');
    Route::get('/{inspectionId}/pdf', [FieldInspectionController::class, 'download'])->whereUuid('inspectionId')->middleware('throttle:field-inspections-pdf');
});
