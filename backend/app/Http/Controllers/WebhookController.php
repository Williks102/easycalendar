<?php

namespace App\Http\Controllers;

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
}
