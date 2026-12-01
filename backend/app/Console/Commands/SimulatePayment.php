<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Payments\FakePaymentProvider;
use App\Payments\PaymentEvent;
use App\Payments\PaymentProcessor;
use App\Payments\PaymentStatus;
use Illuminate\Console\Command;

class SimulatePayment extends Command
{
    protected $signature = 'payments:simulate {ref : référence du paiement simulé} {status : succeeded ou failed} {--lost-webhook : ne pas envoyer le webhook (la réconciliation le retrouvera)}';

    protected $description = 'Développement : simule la réponse du fournisseur factice pour un paiement';

    public function handle(FakePaymentProvider $fake, PaymentProcessor $processor): int
    {
        $status = PaymentStatus::tryFrom($this->argument('status'));
        $payment = Payment::where('provider', 'fake')->where('provider_ref', $this->argument('ref'))->first();

        if (! $status || $status === PaymentStatus::Pending || ! $payment) {
            $this->error('Paiement simulé introuvable, ou statut invalide (succeeded ou failed).');

            return self::FAILURE;
        }

        $fake->remember($payment->provider_ref, $status, $payment->amount_xof);

        if ($this->option('lost-webhook')) {
            $this->info('État simulé sans webhook : payments:reconcile le prendra en compte.');

            return self::SUCCESS;
        }

        $processor->handle('fake', new PaymentEvent($payment->provider_ref, $status, $payment->amount_xof, ['source' => 'artisan']), 'webhook');
        $this->info("Webhook simulé : paiement {$payment->fresh()->status}.");

        return self::SUCCESS;
    }
}
