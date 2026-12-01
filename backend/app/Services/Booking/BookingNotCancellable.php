<?php

namespace App\Services\Booking;

use RuntimeException;

/** Le rendez-vous n'est plus dans un état qui permet de l'annuler. */
class BookingNotCancellable extends RuntimeException {}
