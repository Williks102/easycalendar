<?php

namespace App\Http\Controllers;

use App\Events\BookingCancelled;
use App\Http\BookingView;
use App\Models\Booking;
use App\Models\Payment;
use App\Payments\CheckoutService;
use App\Payments\PaymentProviderException;
use App\Services\Booking\BookingCancellation;
use App\Services\Booking\BookingNotCancellable;
use App\Services\Booking\BookingRescheduler;
use App\Services\Booking\SlotCalculator;
use App\Services\Booking\SlotUnavailableException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Rendez-vous lu par son jeton (lien envoyé au client) : sans compte. */
class PublicBookingController extends Controller
{
    public function show(string $token, BookingCancellation $policy): JsonResponse
    {
        $booking = $this->find($token);
        $now = CarbonImmutable::now();
        $active = in_array($booking->status, Booking::ACTIVE_STATUSES, true) && $booking->starts_at > $now;
        $paid = $booking->payments()->where('status', Payment::SUCCEEDED)->exists();
        $free = $policy->isFreeCancellation($booking, $now);

        return response()->json([
            ...BookingView::make($booking),
            // Ce que le client peut faire, et le sort de l'acompte s'il annule maintenant.
            'can_cancel' => $active,
            'can_reschedule' => $booking->status === Booking::CONFIRMED && $free,
            'free_cancellation_hours' => config('booking.free_cancellation_hours'),
            'cancellation_deposit' => ! $paid ? 'none' : ($free ? 'refund' : 'kept'),
        ]);
    }

    /** Annule selon la politique : plus de 24 h avant, l'acompte est remboursé ; sinon le professionnel le garde. */
    public function cancel(string $token, BookingCancellation $cancellation): JsonResponse
    {
        $booking = $this->find($token);

        try {
            $outcome = $cancellation->cancel($booking, BookingCancelled::BY_CUSTOMER);
        } catch (BookingNotCancellable $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['status' => $booking->status, 'deposit' => $outcome]);
    }

    /** Créneaux libres pour reporter ce rendez-vous (le rendez-vous lui-même n'occupe plus son créneau). */
    public function slots(Request $request, string $token, SlotCalculator $calculator): JsonResponse
    {
        $booking = $this->find($token)->load(['professional', 'service']);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        $today = CarbonImmutable::now($booking->professional->timezone)->startOfDay();
        $day = CarbonImmutable::createFromFormat('Y-m-d', $data['date'], $booking->professional->timezone)->startOfDay();
        if ($day < $today || $day > $today->addDays(config('booking.max_days_ahead'))) {
            throw ValidationException::withMessages(['date' => "Cette date n'est pas proposée."]);
        }

        $slots = $calculator->freeSlots($booking->professional, $booking->service, $data['date'], null, $booking->id);

        return response()->json([
            'date' => $data['date'],
            'timezone' => $booking->professional->timezone,
            'slots' => array_map(fn (CarbonImmutable $s) => $s->format('Y-m-d\TH:i:s\Z'), $slots),
        ]);
    }

    /** Reporte sur un autre créneau libre, plus de 24 h avant ; l'acompte est reporté sur le nouveau créneau. */
    public function reschedule(Request $request, string $token, BookingRescheduler $rescheduler): JsonResponse
    {
        $data = $request->validate(['starts_at' => ['required', 'date_format:Y-m-d\TH:i:s\Z']]);
        $booking = $this->find($token);

        try {
            $moved = $rescheduler->reschedule($booking, CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $data['starts_at'], 'UTC'));
        } catch (BookingNotCancellable|SlotUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(BookingView::make($moved));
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
