<?php

namespace App\Http\Controllers;

use App\Models\Professional;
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
     * Crée un rendez-vous `pending_payment` (créneau retenu 10 minutes).
     * Le paiement mobile money arrive au lot 3 : `payment` vaut null en attendant.
     */
    public function store(Request $request, string $slug, BookingService $bookings): JsonResponse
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

        try {
            $booking = $bookings->create($pro, $service, $startsAt, $data['customer']);
        } catch (SlotUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json([
            'booking_id' => $booking->id,
            'status' => $booking->status,
            'starts_at' => $booking->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'ends_at' => $booking->ends_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'hold_expires_at' => $booking->hold_expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'service' => ['id' => $service->id, 'name' => $service->name],
            'deposit_xof' => $service->deposit_xof,
            'payment' => null,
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
