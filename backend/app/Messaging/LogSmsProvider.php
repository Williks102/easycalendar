<?php

namespace App\Messaging;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Pilote de développement : écrit le SMS dans les journaux, n'envoie rien. Refusé en production. */
class LogSmsProvider implements SmsProvider
{
    public function __construct()
    {
        if (app()->environment('production')) {
            throw new MessageSendException("Aucun fournisseur SMS n'est configuré (le pilote « log » est interdit en production).");
        }
    }

    public function send(string $to, string $text): ?string
    {
        $id = 'sms_'.Str::lower(Str::random(20));
        Log::info('SMS (développement)', ['id' => $id, 'to' => $to, 'text' => $text]);

        return $id;
    }
}
