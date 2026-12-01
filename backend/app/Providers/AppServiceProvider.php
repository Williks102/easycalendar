<?php

namespace App\Providers;

use App\Events\BookingCancelled;
use App\Events\BookingConfirmed;
use App\Events\BookingExpired;
use App\Events\BookingRescheduled;
use App\Listeners\ScheduleMessages;
use App\Services\Otp\LogOtpSender;
use App\Services\Otp\OtpSender;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Fournisseur d'OTP à choisir (docs/DECISIONS.md, décision 5) ; en attendant, les codes vont dans les journaux.
        $this->app->bind(OtpSender::class, LogOtpSender::class);
    }

    public function boot(): void
    {
        // Messages liés aux rendez-vous (docs/NOTIFICATIONS.md).
        Event::listen(BookingConfirmed::class, [ScheduleMessages::class, 'onConfirmed']);
        Event::listen(BookingRescheduled::class, [ScheduleMessages::class, 'onRescheduled']);
        Event::listen(BookingCancelled::class, [ScheduleMessages::class, 'onCancelled']);
        Event::listen(BookingExpired::class, [ScheduleMessages::class, 'onExpired']);

        // Limite les coûts SMS et le brute-force : 3 demandes / 10 min par numéro, 10 par IP.
        RateLimiter::for('otp-request', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by('otp-phone:'.$request->input('phone')),
            Limit::perMinutes(10, 10)->by('otp-ip:'.$request->ip()),
        ]);
        RateLimiter::for('otp-verify', fn (Request $request) => [
            Limit::perMinutes(10, 10)->by('otp-verify:'.$request->input('phone')),
            Limit::perMinutes(10, 30)->by('otp-verify-ip:'.$request->ip()),
        ]);

        RateLimiter::for('public-booking-change', fn (Request $request) => Limit::perMinute(10)->by('booking-change:'.$request->ip()));
        RateLimiter::for('public-token', fn (Request $request) => Limit::perMinute(60)->by('token:'.$request->ip()));

        // Routes publiques : évite le balayage des créneaux et la réservation en rafale.
        RateLimiter::for('public-slots', fn (Request $request) => Limit::perMinute(60)->by('slots:'.$request->ip()));
        RateLimiter::for('public-bookings', fn (Request $request) => [
            Limit::perMinute(5)->by('bookings-ip:'.$request->ip()),
            Limit::perMinutes(10, 5)->by('bookings-phone:'.$request->input('customer.phone')),
        ]);
    }
}
