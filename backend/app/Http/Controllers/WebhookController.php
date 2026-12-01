<?php

namespace App\Http\Controllers;

use App\Messaging\DeliveryStatus;
use App\Messaging\InvalidMessagingWebhook;
use App\Messaging\MessagingManager;
use App\Messaging\ReminderPlanner;
use App\Models\Reminder;
use App\Payments\InvalidWebhookSignature;
use App\Payments\PaymentManager;
use App\Payments\PaymentProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    /**
     * Notification de paiement. La signature est vérifiée avant tout traitement (400 si fausse) ;
     * un doublon déjà traité répond 200 (idempotence : le fournisseur ne doit pas réessayer).
     */
    public function payment(Request $request, string $provider, PaymentManager $payments, PaymentProcessor $processor): JsonResponse
    {
        if (! $payments->has($provider)) {
            return response()->json(['message' => 'Fournisseur inconnu.'], 404);
        }

        $allowed = config("payments.webhook_allowed_ips.$provider", []);
        if ($allowed !== [] && ! in_array($request->ip(), $allowed, true)) {
            return response()->json(['message' => 'Origine refusée.'], 403);
        }

        try {
            $event = $payments->provider($provider)->parseWebhook($request);
        } catch (InvalidWebhookSignature) {
            return response()->json(['message' => 'Signature invalide.'], 400);
        }

        $processor->handle($provider, $event, 'webhook');

        return response()->json(['message' => 'ok']);
    }

    /**
     * Statuts de livraison WhatsApp. Signature vérifiée avant tout traitement (400 si fausse) ; 200 pour
     * tout contenu valide, même un identifiant inconnu (le fournisseur ne doit pas réessayer).
     * « Livré » ne peut pas être effacé par un statut plus ancien ; « échec » déclenche le repli SMS.
     */
    public function whatsapp(Request $request, MessagingManager $messaging, ReminderPlanner $planner): JsonResponse
    {
        try {
            $statuses = $messaging->whatsapp()->parseStatusWebhook($request);
        } catch (InvalidMessagingWebhook) {
            return response()->json(['message' => 'Signature invalide.'], 400);
        }

        foreach ($statuses as $status) {
            $reminder = Reminder::where('channel', 'whatsapp')->where('provider_message_id', $status->providerMessageId)->first();
            if (! $reminder || $reminder->status === 'delivered') {
                continue;
            }

            if ($status->status === DeliveryStatus::DELIVERED) {
                $reminder->update(['status' => 'delivered', 'error' => null]);
            } elseif ($status->status === DeliveryStatus::FAILED) {
                $reminder->update(['status' => 'failed', 'error' => mb_substr((string) $status->error, 0, 500) ?: 'Échec de livraison WhatsApp']);
                $planner->fallbackToSms($reminder);
            }
        }

        return response()->json(['message' => 'ok']);
    }
}
