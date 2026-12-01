<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Professional;
use App\Payments\CheckoutService;
use App\Payments\PaymentProviderException;
use App\Services\Booking\BookingService;
use App\Services\Booking\SlotCalculator;
use App\Services\Booking\SlotUnavailableException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Routes publiques de la page de réservation : pas de compte client (docs/API.md). */
class PublicController extends Controller
{
    private const PHONE_RULE = ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'];

    public function show(string $slug): JsonResponse
    {
        $pro = $this->professional($slug);

        return response()->json([
            'slug' => $pro->slug,
            'name' => $pro->name,
            'business_name' => $pro->business_name,
            'address' => $pro->address,
            'timezone' => $pro->timezone,
            'services' => $pro->services()->where('is_active', true)->orderBy('id')
                ->get(['id', 'name', 'duration_min', 'price_xof', 'deposit_xof']),
        ]);
    }

    /** Créneaux libres d'un jour : débuts en UTC, avec le fuseau du professionnel. */
    public function slots(Request $request, string $slug, SlotCalculator $calculator): JsonResponse
    {
        $pro = $this->professional($slug);

        $data = $request->validate([
            'service_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        $service = $this->activeService($pro, (int) $data['service_id']);
        $this->assertDateInRange($data['date'], $pro->timezone);

        $slots = $calculator->freeSlots($pro, $service, $data['date']);

        return response()->json([
            'date' => $data['date'],
            'timezone' => $pro->timezone,
            'slots' => array_map(fn (CarbonImmutable $s) => $s->format('Y-m-d\TH:i:s\Z'), $slots),
        ]);
    }

    /**
     * Crée un rendez-vous `pending_payment` (créneau retenu 10 minutes) et lance le paiement de
     * l'acompte. Sans acompte, le rendez-vous est confirmé tout de suite.
     */
    public function store(Request $request, string $slug, BookingService $bookings, CheckoutService $checkout): JsonResponse
    {
        $pro = $this->professional($slug);

        $data = $request->validate([
            'service_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:120'],
            'customer.phone' => self::PHONE_RULE,
            'operator' => ['sometimes', 'nullable', Rule::in(['wave', 'orange', 'mtn', 'moov'])],
        ]);

        $service = $this->activeService($pro, (int) $data['service_id']);
        $startsAt = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $data['starts_at'], 'UTC');

        if ($service->deposit_xof > 0 && empty($data['operator'])) {
            throw ValidationException::withMessages(['operator' => "Choisissez l'opérateur avec lequel vous payez l'acompte."]);
        }

        try {
            $booking = $bookings->create($pro, $service, $startsAt, $data['customer'], $data['operator'] ?? null);
        } catch (SlotUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        $payment = null;
        if ($booking->status === Booking::PENDING_PAYMENT) {
            try {
                $charge = $checkout->charge($booking->payments()->firstOrFail());
                $payment = [
                    'amount_xof' => $service->deposit_xof,
                    'checkout_url' => $charge->checkoutUrl,
                    'instructions' => $charge->instructions,
                ];
            } catch (PaymentProviderException) {
                // Le paiement n'a pas pu démarrer : on libère le créneau tout de suite.
                $booking->update(['status' => Booking::EXPIRED]);

                return response()->json(['message' => 'Le paiement est momentanément indisponible. Réessayez dans un instant.'], 502);
            }
        }

        return response()->json([
            'booking_id' => $booking->id,
            // Jeton du rendez-vous : le client l'utilise pour suivre le paiement, annuler ou reporter.
            'token' => $booking->cancel_token,
            'status' => $booking->status,
            'starts_at' => $booking->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'ends_at' => $booking->ends_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'hold_expires_at' => $booking->hold_expires_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'service' => ['id' => $service->id, 'name' => $service->name],
            'deposit_xof' => $service->deposit_xof,
            'payment' => $payment,
        ], 201);
    }

    /** Un compte suspendu n'a plus de page publique. */
    private function professional(string $slug): Professional
    {
        return Professional::where('slug', $slug)->where('status', 'active')->firstOrFail();
    }

    private function activeService(Professional $pro, int $id)
    {
        return $pro->services()->where('is_active', true)->findOrFail($id);
    }

    private function assertDateInRange(string $date, string $timezone): void
    {
        $day = CarbonImmutable::createFromFormat('Y-m-d', $date, $timezone)->startOfDay();
        $today = CarbonImmutable::now($timezone)->startOfDay();

        if ($day < $today || $day > $today->addDays(config('booking.max_days_ahead'))) {
            throw ValidationException::withMessages([
                'date' => 'La date doit être comprise entre aujourd\'hui et '.config('booking.max_days_ahead').' jours.',
            ]);
        }
    }
}
