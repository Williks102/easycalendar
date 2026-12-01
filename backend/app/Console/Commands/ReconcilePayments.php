<?php

namespace App\Console\Commands;

use App\Payments\PaymentReconciler;
use Illuminate\Console\Command;

class ReconcilePayments extends Command
{
    protected $signature = 'payments:reconcile';

    protected $description = 'Interroge le fournisseur pour les paiements restés en attente (webhook perdu)';

    public function handle(PaymentReconciler $reconciler): int
    {
        $stats = $reconciler->reconcile();
        $this->info("{$stats['checked']} interrogé(s), {$stats['updated']} mis à jour, {$stats['abandoned']} abandonné(s).");

        return self::SUCCESS;
    }
}
