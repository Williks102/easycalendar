<?php

namespace App\Payments;

use App\Models\Booking;
use App\Models\Payment;
use Carbon\CarbonImmutable;

/** Lance le paiement de l'acompte chez le fournisseur. L'appel réseau se fait hors de toute transaction. */
class CheckoutService
{
    public function __construct(private PaymentManager $payments) {}

    /** Crée la ligne `pending` d'un paiement (à faire dans la transaction qui crée le rendez-vous). */
    public function newPayment(Booking $booking, string $operator): Payment
    {
        return Payment::create([
            'booking_id' => $booking->id,
            'amount_xof' => $booking->service->deposit_xof,
            'operator' => $operator,
            'provider' => $this->payments->defaultName(),
            'status' => Payment::PENDING,
        ]);
    }

    /**
     * Demande le paiement au fournisseur et enregistre sa référence.
     *
     * @throws PaymentProviderException le paiement est alors marqué `failed`
     */
    public function charge(Payment $payment): ChargeResult
    {
        $booking = $payment->booking()->with(['service', 'customer'])->firstOrFail();

        try {
            $result = $this->payments->provider($payment->provider)
                ->createCharge($booking, $payment->operator, $booking->customer->phone_whatsapp);
        } catch (PaymentProviderException $e) {
            $payment->update([
                'status' => Payment::FAILED,
                'raw_payload' => [...($payment->raw_payload ?? []), [
                    'received_at' => CarbonImmutable::now()->toIso8601String(),
                    'source' => 'create_charge',
                    'status' => 'failed',
                    'payload' => ['error' => $e->getMessage()],
                ]],
            ]);

            throw $e;
        }

        $payment->update(['provider_ref' => $result->providerRef]);

        return $result;
    }
}
