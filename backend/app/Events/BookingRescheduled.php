<?php

namespace App\Events;

use App\Models\Booking;

class BookingRescheduled
{
    public function __construct(public readonly Booking $booking) {}
}
