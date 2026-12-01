<?php

namespace Tests\Support;

use App\Messaging\DeliveryStatus;
use App\Messaging\MessageSendException;
use App\Messaging\WhatsAppProvider;
use Illuminate\Http\Request;

/** Double de test : garde les messages « envoyés » et peut simuler une panne. */
class RecordingWhatsApp implements WhatsAppProvider
{
    /** @var list<array{id: string, to: string, template: string, params: array, text: string}> */
    public static array $sent = [];

    /** Numéros pour lesquels l'envoi échoue. */
    public static array $failFor = [];

    public static bool $failAll = false;

    public static function reset(): void
    {
        self::$sent = [];
        self::$failFor = [];
        self::$failAll = false;
    }

    public function send(string $to, string $template, array $params, string $text): string
    {
        if (self::$failAll || in_array($to, self::$failFor, true)) {
            throw new MessageSendException('Fournisseur WhatsApp indisponible');
        }
        $id = 'wamid_test_'.(count(self::$sent) + 1);
        self::$sent[] = compact('id', 'to', 'template', 'params', 'text');

        return $id;
    }

    public function parseStatusWebhook(Request $request): array
    {
        return array_map(fn ($s) => new DeliveryStatus($s['id'], $s['status'], $s['error'] ?? null), $request->input('statuses', []));
    }

    public static function toNumber(string $to): array
    {
        return array_values(array_filter(self::$sent, fn ($m) => $m['to'] === $to));
    }
}
