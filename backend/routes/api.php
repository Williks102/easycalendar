<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AvailabilityController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\DevPaymentController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\PublicBookingController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 défini dans bootstrap/app.php.

Route::post('/auth/otp/request', [AuthController::class, 'requestOtp'])->middleware('throttle:otp-request');
Route::post('/auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');

// Notifications des fournisseurs : pas d'authentification, la signature fait foi.
Route::post('/webhooks/payments/{provider}', [WebhookController::class, 'payment']);
Route::post('/webhooks/whatsapp', [WebhookController::class, 'whatsapp']);

// Rendez-vous consulté par son jeton (lien envoyé au client).
Route::prefix('public/bookings/{token}')->middleware('throttle:public-token')->group(function () {
    Route::get('/', [PublicBookingController::class, 'show']);
    Route::post('/payments', [PublicBookingController::class, 'pay']);
    Route::post('/cancel', [PublicBookingController::class, 'cancel'])->middleware('throttle:public-booking-change');
    Route::get('/slots', [PublicBookingController::class, 'slots']);
    Route::post('/reschedule', [PublicBookingController::class, 'reschedule'])->middleware('throttle:public-booking-change');
});

// Simulation de paiement, seulement avec le fournisseur factice et hors production.
if (config('payments.default') === 'fake' && ! app()->environment('production')) {
    Route::post('/dev/fake-payments/{ref}', [DevPaymentController::class, 'simulate']);
}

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

    // Administration : comptes dont le numéro est dans ADMIN_PHONES.
    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::get('/payments', [AdminController::class, 'payments']);
        Route::post('/payments/{id}/refunded', [AdminController::class, 'markRefunded'])->whereNumber('id');
        Route::get('/reminders', [AdminController::class, 'reminders']);
        Route::get('/professionals', [AdminController::class, 'professionals']);
        Route::patch('/professionals/{id}', [AdminController::class, 'updateProfessional'])->whereNumber('id');
    });

    Route::get('/bookings', [BookingController::class, 'index']);
    Route::patch('/bookings/{id}', [BookingController::class, 'update'])->whereNumber('id');

    Route::get('/availability', [AvailabilityController::class, 'show']);
    Route::put('/availability', [AvailabilityController::class, 'replaceRules']);
    Route::post('/availability/exceptions', [AvailabilityController::class, 'storeException']);
    Route::delete('/availability/exceptions/{id}', [AvailabilityController::class, 'destroyException'])->whereNumber('id');
});
