<?php

namespace App\Http;

use App\Models\Booking;

/** Représentation publique d'un rendez-vous, lue par son jeton (jamais le jeton lui-même ni le téléphone du pro). */
class BookingView
{
    public static function make(Booking $booking): array
    {
        $booking->loadMissing(['service', 'professional', 'customer', 'payments']);
        $latestPayment = $booking->payments->sortByDesc('id')->first();
        $iso = fn ($date) => $date?->utc()->format('Y-m-d\TH:i:s\Z');

        return [
            'status' => $booking->status,
            'starts_at' => $iso($booking->starts_at),
            'ends_at' => $iso($booking->ends_at),
            'hold_expires_at' => $iso($booking->hold_expires_at),
            'customer_name' => $booking->customer->name,
            'deposit_xof' => $booking->service->deposit_xof,
            'payment_status' => $latestPayment?->status,
            'service' => [
                'id' => $booking->service->id,
                'name' => $booking->service->name,
                'duration_min' => $booking->service->duration_min,
                'price_xof' => $booking->service->price_xof,
            ],
            'professional' => [
                'slug' => $booking->professional->slug,
                'name' => $booking->professional->name,
                'business_name' => $booking->professional->business_name,
                'address' => $booking->professional->address,
                'timezone' => $booking->professional->timezone,
            ],
        ];
    }
}
