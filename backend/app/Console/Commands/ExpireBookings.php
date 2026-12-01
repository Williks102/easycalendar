<?php

namespace App\Console\Commands;

use App\Services\Booking\BookingExpirer;
use Illuminate\Console\Command;

class ExpireBookings extends Command
{
    protected $signature = 'bookings:expire';

    protected $description = 'Libère les créneaux retenus dont le délai de paiement est dépassé';

    public function handle(BookingExpirer $expirer): int
    {
        $this->info($expirer->expireDue().' rendez-vous expiré(s).');

        return self::SUCCESS;
    }
}
