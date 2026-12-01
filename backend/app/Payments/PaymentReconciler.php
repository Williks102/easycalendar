<?php

namespace App\Payments;

use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Réconciliation : interroge le fournisseur pour les paiements restés `pending`, au cas où
 * un webhook aurait été perdu. Planifiée toutes les 5 minutes.
 */
class PaymentReconciler
{
    public function __construct(private PaymentManager $payments, private PaymentProcessor $processor) {}

    /** @return array{checked: int, updated: int, abandoned: int} */
    public function reconcile(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $stats = ['checked' => 0, 'updated' => 0, 'abandoned' => 0];

        // Un paiement dont l'appel au fournisseur n'a jamais abouti n'a pas de référence : rien à interroger.
        Payment::where('status', Payment::PENDING)->whereNull('provider_ref')
            ->where('created_at', '<=', $now->subMinutes(15))
            ->each(function (Payment $p) use (&$stats) {
                $this->abandon($p, 'sans référence fournisseur', $stats);
            });

        Payment::where('status', Payment::PENDING)->whereNotNull('provider_ref')
            ->where('created_at', '<=', $now->subMinutes(config('payments.reconcile_min_age_minutes')))
            ->orderBy('id')
            ->each(function (Payment $payment) use ($now, &$stats) {
                $stats['checked']++;

                try {
                    $event = $this->payments->provider($payment->provider)->getStatus($payment->provider_ref);
                } catch (\Throwable $e) {
                    Log::warning('Réconciliation impossible', ['payment' => $payment->id, 'error' => $e->getMessage()]);

                    return;
                }

                if ($event->status === PaymentStatus::Pending) {
                    if ($payment->created_at <= $now->subHours(config('payments.abandon_after_hours'))) {
                        $this->abandon($payment, 'jamais validé', $stats);
                    }

                    return;
                }

                $this->processor->apply($payment->id, $event, 'reconciliation');
                $stats['updated']++;
            });

        return $stats;
    }

    private function abandon(Payment $payment, string $reason, array &$stats): void
    {
        $this->processor->apply($payment->id, new PaymentEvent(
            providerRef: (string) $payment->provider_ref,
            status: PaymentStatus::Failed,
            raw: ['reason' => "abandonné ($reason)"],
        ), 'reconciliation');
        $stats['abandoned']++;
    }
}
