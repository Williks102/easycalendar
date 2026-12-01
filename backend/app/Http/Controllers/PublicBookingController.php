<?php

namespace App\Http\Controllers;

use App\Http\BookingView;
use App\Models\Booking;
use App\Models\Payment;
use App\Payments\CheckoutService;
use App\Payments\PaymentProviderException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Rendez-vous lu par son jeton (lien envoyé au client) : sans compte. */
class PublicBookingController extends Controller
{
    public function show(string $token): JsonResponse
    {
        return response()->json(BookingView::make($this->find($token)));
    }

    /**
     * Nouvel essai de paiement après un échec : le rendez-vous reste `pending_payment` jusqu'à
     * l'expiration de la retenue (docs/PAYMENTS.md).
     */
    public function pay(Request $request, string $token, CheckoutService $checkout): JsonResponse
    {
        $data = $request->validate(['operator' => ['required', Rule::in(['wave', 'orange', 'mtn', 'moov'])]]);
        $booking = $this->find($token);

        if ($booking->status !== Booking::PENDING_PAYMENT || $booking->hold_expires_at <= CarbonImmutable::now()) {
            return response()->json(['message' => "Ce créneau n'est plus retenu. Recommencez la réservation."], 409);
        }
        if ($booking->payments()->where('status', Payment::PENDING)->exists()) {
            return response()->json(['message' => 'Un paiement est déjà en cours pour ce rendez-vous.'], 409);
        }

        $payment = $checkout->newPayment($booking, $data['operator']);

        try {
            $charge = $checkout->charge($payment);
        } catch (PaymentProviderException) {
            return response()->json(['message' => 'Le paiement est momentanément indisponible. Réessayez dans un instant.'], 502);
        }

        return response()->json([
            'amount_xof' => $payment->amount_xof,
            'checkout_url' => $charge->checkoutUrl,
            'instructions' => $charge->instructions,
        ], 201);
    }

    private function find(string $token): Booking
    {
        return Booking::where('cancel_token', $token)->with('service')->firstOrFail();
    }
}
