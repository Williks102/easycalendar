<?php

namespace App\Payments;

use App\Models\Booking;
use Illuminate\Http\Request;

/**
 * Agrégateur de paiement mobile money (Wave, Orange Money, MTN, Moov).
 *
 * Le code métier ne parle qu'à cette interface : ne jamais appeler le SDK d'un opérateur
 * depuis un contrôleur (CLAUDE.md). Remboursement automatique : V2.
 */
interface PaymentProvider
{
    /**
     * Crée un paiement de l'acompte du rendez-vous et renvoie la référence fournisseur
     * avec un lien ou une demande de validation.
     *
     * @throws PaymentProviderException si le fournisseur refuse ou est injoignable
     */
    public function createCharge(Booking $booking, string $operator, string $phone): ChargeResult;

    /**
     * Interroge l'état d'un paiement (réconciliation des webhooks perdus).
     *
     * @throws PaymentProviderException si le fournisseur est injoignable
     */
    public function getStatus(string $providerRef): PaymentEvent;

    /**
     * Vérifie la signature d'un webhook et renvoie un événement normalisé.
     * La signature est vérifiée avant tout traitement.
     *
     * @throws InvalidWebhookSignature si la signature est absente ou fausse
     */
    public function parseWebhook(Request $request): PaymentEvent;
}
