<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuse les identifiants de page qui entreraient en conflit avec une route du frontend
 * (ex. /dashboard) ou des fichiers techniques : la page publique d'un professionnel
 * est servie à la racine, /{slug}.
 */
class NotReservedSlug implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (in_array(strtolower((string) $value), config('booking.reserved_slugs'), true)) {
            $fail('Cet identifiant est réservé, choisissez-en un autre.');
        }
    }
}
