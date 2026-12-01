<?php

namespace App\Services\Booking;

use App\Events\BookingExpired;
use App\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Libère les créneaux retenus dont le délai est dépassé (rendez-vous `pending_payment` -> `expired`). */
class BookingExpirer
{
    /**
     * @param  int|null  $professionalId  limite à un professionnel (appelé pendant une réservation)
     * @return int nombre de rendez-vous expirés
     */
    public function expireDue(?CarbonImmutable $now = null, ?int $professionalId = null): int
    {
        $now ??= CarbonImmutable::now();
        $expired = 0;

        Booking::query()
            ->where('status', Booking::PENDING_PAYMENT)
            ->where('hold_expires_at', '<=', $now)
            ->when($professionalId, fn ($q) => $q->where('professional_id', $professionalId))
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $id) use ($now, &$expired) {
                $booking = DB::transaction(function () use ($id, $now) {
                    // Verrou puis revérification : un paiement peut avoir confirmé le rendez-vous entre-temps.
                    $booking = Booking::whereKey($id)->lockForUpdate()->first();
                    if (! $booking || $booking->status !== Booking::PENDING_PAYMENT || $booking->hold_expires_at > $now) {
                        return null;
                    }
                    $booking->update(['status' => Booking::EXPIRED]);

                    return $booking;
                });

                if ($booking) {
                    $expired++;
                    event(new BookingExpired($booking));
                }
            });

        return $expired;
    }
}
