<?php

namespace App\Payments;

use App\Events\BookingConfirmed;
use App\Events\PaymentRefundDue;
use App\Models\Booking;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applique un événement de paiement (webhook ou réconciliation) de façon idempotente.
 *
 * La ligne du paiement est verrouillée : un même événement reçu deux fois, ou un webhook
 * qui arrive en même temps que la réconciliation, ne confirme le rendez-vous qu'une fois.
 */
class PaymentProcessor
{
    /** Code SQLSTATE d'une violation de contrainte d'exclusion (bookings_no_overlap). */
    private const EXCLUSION_VIOLATION = '23P01';

    /**
     * @param  string  $source  'webhook' ou 'reconciliation' : conservé avec le contenu brut
     * @return Payment|null le paiement concerné, null si la référence est inconnue
     */
    public function handle(string $providerName, PaymentEvent $event, string $source): ?Payment
    {
        $payment = Payment::where('provider', $providerName)->where('provider_ref', $event->providerRef)->first();

        if (! $payment) {
            // Référence inconnue : on répond quand même 200 au fournisseur (pas de nouvel essai inutile).
            Log::warning('Événement de paiement pour une référence inconnue', ['provider' => $providerName, 'ref' => $event->providerRef]);

            return null;
        }

        return $this->apply($payment->id, $event, $source);
    }

    public function apply(int $paymentId, PaymentEvent $event, string $source): Payment
    {
        $confirmed = null;
        $refundDue = null;

        $payment = DB::transaction(function () use ($paymentId, $event, $source, &$confirmed, &$refundDue) {
            $payment = Payment::whereKey($paymentId)->lockForUpdate()->firstOrFail();

            // Contenu brut de chaque événement, dans l'ordre d'arrivée (docs/PAYMENTS.md, « Journalisation »).
            $payment->raw_payload = [...($payment->raw_payload ?? []), [
                'received_at' => CarbonImmutable::now()->toIso8601String(),
                'source' => $source,
                'status' => $event->status->value,
                'payload' => $event->raw,
            ]];

            if (in_array($payment->status, [Payment::SUCCEEDED, Payment::REFUND_DUE, Payment::REFUNDED], true)) {
                $payment->save(); // doublon : on garde la trace, rien d'autre ne change

                return $payment;
            }

            match ($event->status) {
                PaymentStatus::Pending => null,
                PaymentStatus::Failed => $payment->status = Payment::FAILED,
                PaymentStatus::Succeeded => $this->succeed($payment, $event, $confirmed, $refundDue),
            };

            $payment->save();

            return $payment;
        });

        // Après validation de la transaction : les écouteurs (messages) ne voient que des données enregistrées.
        if ($confirmed) {
            event(new BookingConfirmed($confirmed));
        }
        if ($refundDue) {
            event(new PaymentRefundDue($refundDue));
        }

        return $payment;
    }

    private function succeed(Payment $payment, PaymentEvent $event, ?Booking &$confirmed, ?Payment &$refundDue): void
    {
        $payment->paid_at = CarbonImmutable::now();

        // Un montant différent de l'acompte attendu n'est jamais accepté tel quel.
        if ($event->amountXof !== null && $event->amountXof !== $payment->amount_xof) {
            Log::warning('Montant de paiement inattendu', ['payment' => $payment->id, 'expected' => $payment->amount_xof, 'received' => $event->amountXof]);
            $payment->status = Payment::REFUND_DUE;
            $refundDue = $payment;

            return;
        }

        $booking = Booking::whereKey($payment->booking_id)->lockForUpdate()->firstOrFail();

        if ($this->confirm($booking)) {
            $payment->status = Payment::SUCCEEDED;
            $confirmed = $booking;
        } else {
            // Paiement tardif sur un créneau repris, rendez-vous annulé, ou deuxième paiement : à rembourser.
            $payment->status = Payment::REFUND_DUE;
            $refundDue = $payment;
        }
    }

    /**
     * Confirme le rendez-vous si c'est encore possible.
     * Paiement tardif : un rendez-vous expiré est confirmé si son créneau est encore libre.
     */
    private function confirm(Booking $booking): bool
    {
        $now = CarbonImmutable::now();

        if ($booking->status === Booking::PENDING_PAYMENT) {
            // Même si la retenue est échue mais pas encore libérée par la tâche d'expiration :
            // le créneau est toujours à lui, on confirme.
            $booking->update(['status' => Booking::CONFIRMED, 'hold_expires_at' => null]);

            return true;
        }

        if ($booking->status !== Booking::EXPIRED || $booking->starts_at <= $now) {
            return false; // déjà confirmé (double paiement), annulé, terminé ou passé
        }

        try {
            // Point de sauvegarde : si la contrainte refuse, la transaction englobante reste utilisable.
            DB::transaction(fn () => $booking->update(['status' => Booking::CONFIRMED, 'hold_expires_at' => null]));

            return true;
        } catch (QueryException $e) {
            if ($e->getCode() === self::EXCLUSION_VIOLATION) {
                return false; // créneau repris par un autre rendez-vous
            }

            throw $e;
        }
    }
}
