<?php

namespace App\Payments;

/** Événement de paiement normalisé, issu d'un webhook ou d'une interrogation du fournisseur. */
final class PaymentEvent
{
    public function __construct(
        public readonly string $providerRef,
        public readonly PaymentStatus $status,
        /** Montant annoncé par le fournisseur, en FCFA entiers ; null s'il ne le précise pas. */
        public readonly ?int $amountXof = null,
        /** Contenu brut reçu, conservé dans payments.raw_payload. */
        public readonly array $raw = [],
    ) {}
}
