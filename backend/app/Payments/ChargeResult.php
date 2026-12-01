<?php

namespace App\Payments;

/** Résultat de la création d'un paiement chez le fournisseur. */
final class ChargeResult
{
    public function __construct(
        /** Référence du paiement chez le fournisseur : clé d'idempotence des webhooks. */
        public readonly string $providerRef,
        /** Lien de paiement, ou null si le fournisseur déclenche une demande de validation sur le téléphone. */
        public readonly ?string $checkoutUrl = null,
        /** Consigne à afficher au client (ex. « Validez le paiement sur votre téléphone »). */
        public readonly ?string $instructions = null,
    ) {}
}
