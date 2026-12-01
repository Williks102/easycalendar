<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\AvailabilityController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\ServiceController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 défini dans bootstrap/app.php.

Route::post('/auth/otp/request', [AuthController::class, 'requestOtp'])->middleware('throttle:otp-request');
Route::post('/auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');

// Page de réservation publique : sans compte client, limitée en débit.
Route::prefix('public/{slug}')->group(function () {
    Route::get('/', [PublicController::class, 'show']);
    Route::get('/slots', [PublicController::class, 'slots'])->middleware('throttle:public-slots');
    Route::post('/bookings', [PublicController::class, 'store'])->middleware('throttle:public-bookings');
});

Route::middleware(['auth:sanctum', 'professional.active'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/me', [MeController::class, 'show']);
    Route::patch('/me', [MeController::class, 'update']);

    Route::apiResource('services', ServiceController::class)->where(['service' => '[0-9]+']);

    Route::get('/bookings', [BookingController::class, 'index']);
    Route::patch('/bookings/{id}', [BookingController::class, 'update'])->whereNumber('id');

    Route::get('/availability', [AvailabilityController::class, 'show']);
    Route::put('/availability', [AvailabilityController::class, 'replaceRules']);
    Route::post('/availability/exceptions', [AvailabilityController::class, 'storeException']);
    Route::delete('/availability/exceptions/{id}', [AvailabilityController::class, 'destroyException'])->whereNumber('id');
});
