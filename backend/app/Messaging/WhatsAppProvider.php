<?php

namespace App\Messaging;

use Illuminate\Http\Request;

/**
 * WhatsApp Business : les messages d'une entreprise passent par des modèles approuvés à l'avance
 * (docs/NOTIFICATIONS.md). Fournisseur à choisir (décision 4) : tout passe par cette interface.
 */
interface WhatsAppProvider
{
    /**
     * Envoie le message d'un modèle approuvé.
     *
     * @param  string  $to  numéro E.164
     * @param  string  $template  nom du modèle (ex. booking_confirmation)
     * @param  list<string>  $params  variables {{1}}, {{2}}… du modèle, dans l'ordre
     * @param  string  $text  texte complet déjà rendu (pour les fournisseurs qui l'acceptent, et pour les journaux)
     * @return string identifiant du message chez le fournisseur (sert à relier le statut de livraison)
     *
     * @throws MessageSendException
     */
    public function send(string $to, string $template, array $params, string $text): string;

    /**
     * Vérifie la signature d'un webhook de statuts et renvoie les statuts de livraison utiles.
     *
     * @return list<DeliveryStatus>
     *
     * @throws InvalidMessagingWebhook
     */
    public function parseStatusWebhook(Request $request): array;
}
