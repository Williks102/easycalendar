<?php

namespace App\Services\Booking;

use RuntimeException;

/** Le créneau demandé vient d'être pris : l'API répond 409. */
class SlotUnavailableException extends RuntimeException {}
