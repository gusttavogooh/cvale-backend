<?php

use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Middleware\EnsureExpectedSessionUser;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::prefix('api/auth')->group(function (): void {
    Route::post('/register', [RegisteredUserController::class, 'store'])->middleware('throttle:auth-register');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login');
    Route::post('/forgot-password', [PasswordResetController::class, 'requestLink'])->middleware('throttle:auth-password-link');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:auth-password-reset');
    Route::middleware('auth')->group(function (): void {
        Route::get('/session', [SessionController::class, 'show']);
        Route::post('/logout', [SessionController::class, 'destroy'])->middleware(EnsureExpectedSessionUser::class);
        Route::get('/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->middleware([EnsureExpectedSessionUser::class, 'signed:relative', 'throttle:6,1'])->name('verification.verify');
        Route::post('/verification-notification', [EmailVerificationController::class, 'resend'])
            ->middleware([EnsureExpectedSessionUser::class, 'throttle:6,1']);
    });
});
