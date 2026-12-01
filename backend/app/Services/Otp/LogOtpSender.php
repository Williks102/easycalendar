<?php

namespace App\Services\Otp;

use Illuminate\Support\Facades\Log;

/** Implémentation de développement : écrit le code dans les journaux, n'envoie rien. */
class LogOtpSender implements OtpSender
{
    public function send(string $phone, string $code): void
    {
        // Écrire les codes dans les journaux en production les exposerait : on refuse plutôt que de continuer.
        if (app()->environment('production')) {
            throw new \RuntimeException("Aucun fournisseur SMS n'est configuré pour envoyer les codes (décision 5 de docs/DECISIONS.md).");
        }

        Log::info('OTP (développement)', ['phone' => $phone, 'code' => $code]);
    }
}
