<?php

use App\Messaging\LogSmsProvider;
use App\Messaging\LogWhatsAppProvider;

return [
    // Fournisseurs de messages. Ils ne sont pas encore choisis (docs/DECISIONS.md, décisions 4 et 5) :
    // « log » écrit les messages dans les journaux (développement et test), refusé en production.
    'whatsapp' => [
        'driver' => env('WHATSAPP_DRIVER', 'log'),
        'drivers' => [
            'log' => LogWhatsAppProvider::class,
        ],
        // Secret HMAC des webhooks de statut du pilote « log » (développement seulement).
        'log_webhook_secret' => env('WHATSAPP_LOG_WEBHOOK_SECRET'),
    ],

    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'drivers' => [
            'log' => LogSmsProvider::class,
        ],
    ],

    // Sans statut de livraison WhatsApp après ce délai (ou en cas d'échec), le message part par SMS.
    'sms_fallback_after_minutes' => 5,

    // Rappels programmés avant le rendez-vous : J-1 (24 h) et H-2 (2 h).
    'reminder_d1_hours' => 24,
    'reminder_h2_hours' => 2,
];
