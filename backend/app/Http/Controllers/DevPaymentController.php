<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Payments\FakePaymentProvider;
use App\Payments\PaymentEvent;
use App\Payments\PaymentProcessor;
use App\Payments\PaymentStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Simulation de paiement pour le développement. Route enregistrée seulement avec le fournisseur
 * « fake » et hors production (voir routes/api.php).
 */
class DevPaymentController extends Controller
{
    public function simulate(Request $request, string $ref, PaymentProcessor $processor, FakePaymentProvider $fake): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['succeeded', 'failed'])]]);
        $payment = Payment::where('provider', 'fake')->where('provider_ref', $ref)->firstOrFail();
        $status = PaymentStatus::from($data['status']);

        $fake->remember($ref, $status, $payment->amount_xof);
        $processor->handle('fake', new PaymentEvent($ref, $status, $payment->amount_xof, ['source' => 'dev-simulation']), 'webhook');

        return response()->json(['status' => $payment->fresh()->status]);
    }
}
