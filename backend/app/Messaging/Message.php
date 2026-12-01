<?php

namespace App\Messaging;

/** Un message prêt à partir : destinataire, modèle WhatsApp, variables et texte complet (utilisé pour le SMS). */
final class Message
{
    public function __construct(
        public readonly string $to,
        public readonly string $template,
        /** @var list<string> */
        public readonly array $params,
        public readonly string $text,
    ) {}
}
