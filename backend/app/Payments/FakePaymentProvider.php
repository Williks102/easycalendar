<?php

namespace App\Payments;

use App\Models\Booking;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Simulateur de développement et de test. Aucun argent ne bouge.
 *
 * Refusé en production : sinon quiconque connaîtrait le secret pourrait confirmer des
 * rendez-vous sans payer. Les états simulés sont gardés dans le cache.
 */
class FakePaymentProvider implements PaymentProvider
{
    public const SIGNATURE_HEADER = 'X-Fake-Signature';

    private const TTL_SECONDS = 7 * 24 * 3600;

    public function __construct()
    {
        if (app()->environment('production')) {
            throw new PaymentProviderException('Le fournisseur de paiement factice est interdit en production.');
        }
    }

    public function createCharge(Booking $booking, string $operator, string $phone): ChargeResult
    {
        $ref = 'fake_'.Str::lower(Str::random(24));
        $amount = $booking->service->deposit_xof;

        Cache::put($this->key($ref), ['status' => PaymentStatus::Pending->value, 'amount_xof' => $amount], self::TTL_SECONDS);

        return new ChargeResult(
            providerRef: $ref,
            checkoutUrl: rtrim(config('app.frontend_url'), '/')."/paiement/simulation/$ref",
            instructions: 'Paiement simulé : ouvrez le lien pour valider ou refuser.',
        );
    }

    public function getStatus(string $providerRef): PaymentEvent
    {
        $state = Cache::get($this->key($providerRef));

        return new PaymentEvent(
            providerRef: $providerRef,
            status: PaymentStatus::from($state['status'] ?? PaymentStatus::Pending->value),
            amountXof: $state['amount_xof'] ?? null,
            raw: ['source' => 'fake-status', 'state' => $state],
        );
    }

    public function parseWebhook(Request $request): PaymentEvent
    {
        $secret = config('payments.fake.webhook_secret');
        $signature = (string) $request->header(self::SIGNATURE_HEADER);

        if (! $secret || ! hash_equals(self::sign($request->getContent(), $secret), $signature)) {
            throw new InvalidWebhookSignature('Signature invalide.');
        }

        $data = json_decode($request->getContent(), true);
        $status = is_array($data) ? PaymentStatus::tryFrom((string) ($data['status'] ?? '')) : null;
        if (! $status || empty($data['provider_ref'])) {
            throw new InvalidWebhookSignature('Contenu du webhook illisible.');
        }

        $this->remember($data['provider_ref'], $status, $data['amount_xof'] ?? null);

        return new PaymentEvent(
            providerRef: (string) $data['provider_ref'],
            status: $status,
            amountXof: isset($data['amount_xof']) ? (int) $data['amount_xof'] : null,
            raw: $data,
        );
    }

    /** Fixe l'état d'un paiement simulé sans envoyer de webhook (simule un webhook perdu). */
    public function remember(string $providerRef, PaymentStatus $status, ?int $amountXof = null): void
    {
        $state = Cache::get($this->key($providerRef), []);
        Cache::put($this->key($providerRef), [
            'status' => $status->value,
            'amount_xof' => $amountXof ?? ($state['amount_xof'] ?? null),
        ], self::TTL_SECONDS);
    }

    public static function sign(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    private function key(string $providerRef): string
    {
        return 'fake-payment:'.$providerRef;
    }
}
