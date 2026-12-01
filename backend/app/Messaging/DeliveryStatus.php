<?php

namespace App\Messaging;

/** Statut de livraison d'un message WhatsApp, normalisé. */
final class DeliveryStatus
{
    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    public function __construct(
        public readonly string $providerMessageId,
        /** DELIVERED ou FAILED (les autres statuts du fournisseur sont ignorés avant d'arriver ici). */
        public readonly string $status,
        public readonly ?string $error = null,
    ) {}
}
