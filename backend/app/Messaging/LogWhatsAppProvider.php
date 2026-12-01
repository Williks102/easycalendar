<?php

namespace App\Messaging;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pilote de développement : écrit le message dans les journaux, n'envoie rien. Refusé en
 * production, où un message « envoyé » nulle part passerait pour livré.
 */
class LogWhatsAppProvider implements WhatsAppProvider
{
    public const SIGNATURE_HEADER = 'X-Whatsapp-Signature';

    public function __construct()
    {
        if (app()->environment('production')) {
            throw new MessageSendException("Aucun fournisseur WhatsApp n'est configuré (le pilote « log » est interdit en production).");
        }
    }

    public function send(string $to, string $template, array $params, string $text): string
    {
        $id = 'wamid_'.Str::lower(Str::random(20));
        Log::info('WhatsApp (développement)', ['id' => $id, 'to' => $to, 'template' => $template, 'text' => $text]);

        return $id;
    }

    public function parseStatusWebhook(Request $request): array
    {
        $secret = config('messaging.whatsapp.log_webhook_secret');
        $signature = (string) $request->header(self::SIGNATURE_HEADER);

        if (! $secret || ! hash_equals(self::sign($request->getContent(), $secret), $signature)) {
            throw new InvalidMessagingWebhook('Signature invalide.');
        }

        $data = json_decode($request->getContent(), true);
        if (! is_array($data) || ! is_array($data['statuses'] ?? null)) {
            throw new InvalidMessagingWebhook('Contenu du webhook illisible.');
        }

        $statuses = [];
        foreach ($data['statuses'] as $item) {
            if (isset($item['id'], $item['status']) && in_array($item['status'], [DeliveryStatus::DELIVERED, DeliveryStatus::FAILED], true)) {
                $statuses[] = new DeliveryStatus((string) $item['id'], $item['status'], $item['error'] ?? null);
            }
        }

        return $statuses;
    }

    public static function sign(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }
}
