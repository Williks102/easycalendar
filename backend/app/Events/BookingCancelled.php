<?php

namespace App\Events;

use App\Models\Booking;

class BookingCancelled
{
    public const BY_CUSTOMER = 'customer';

    public const BY_PRO = 'pro';

    public function __construct(
        public readonly Booking $booking,
        /** Qui a annulé : BY_CUSTOMER ou BY_PRO. */
        public readonly string $by,
    ) {}
}
