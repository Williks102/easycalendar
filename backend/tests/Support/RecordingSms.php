<?php

namespace Tests\Support;

use App\Messaging\MessageSendException;
use App\Messaging\SmsProvider;

class RecordingSms implements SmsProvider
{
    /** @var list<array{id: string, to: string, text: string}> */
    public static array $sent = [];

    public static bool $failAll = false;

    public static function reset(): void
    {
        self::$sent = [];
        self::$failAll = false;
    }

    public function send(string $to, string $text): ?string
    {
        if (self::$failAll) {
            throw new MessageSendException('Fournisseur SMS indisponible');
        }
        $id = 'sms_test_'.(count(self::$sent) + 1);
        self::$sent[] = compact('id', 'to', 'text');

        return $id;
    }
}
