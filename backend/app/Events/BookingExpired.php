<?php

namespace App\Events;

use App\Models\Booking;

class BookingExpired
{
    public function __construct(public readonly Booking $booking) {}
}
