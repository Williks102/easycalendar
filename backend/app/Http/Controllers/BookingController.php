<?php

namespace App\Http\Controllers;

use App\Events\BookingCancelled;
use App\Models\Booking;
use App\Services\Booking\BookingCancellation;
use App\Services\Booking\BookingNotCancellable;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Agenda du professionnel : liste filtrée et changement de statut. */
class BookingController extends Controller
{
    /** Statuts que le professionnel peut poser, avec les statuts de départ autorisés. */
    private const TRANSITIONS = [
        Booking::CANCELLED_BY_PRO => [Booking::PENDING_PAYMENT, Booking::CONFIRMED],
        Booking::COMPLETED => [Booking::CONFIRMED],
        Booking::NO_SHOW => [Booking::CONFIRMED],
    ];

    /**
     * GET /bookings?from=&to=&status= : `from` et `to` sont des jours (Y-m-d, bornes incluses)
     * dans le fuseau du professionnel ; par défaut, aujourd'hui et les 7 jours suivants.
     */
    public function index(Request $request): JsonResponse
    {
        $pro = $request->user();

        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['sometimes', Rule::in($this->statuses())],
        ]);

        $today = CarbonImmutable::now($pro->timezone)->startOfDay();
        $from = isset($data['from']) ? CarbonImmutable::createFromFormat('Y-m-d', $data['from'], $pro->timezone)->startOfDay() : $today;
        $to = isset($data['to']) ? CarbonImmutable::createFromFormat('Y-m-d', $data['to'], $pro->timezone)->endOfDay() : $today->addDays(7)->endOfDay();

        if ($from->diffInDays($to) > 93) {
            throw ValidationException::withMessages(['to' => 'La période ne peut pas dépasser 93 jours.']);
        }

        $bookings = $pro->bookings()
            ->with(['service:id,name,duration_min,price_xof,deposit_xof', 'customer:id,name,phone_whatsapp'])
            ->whereBetween('starts_at', [$from->utc(), $to->utc()])
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderBy('starts_at')
            ->get();

        return response()->json($bookings);
    }

    /** PATCH /bookings/{id} : annule, marque `completed` ou `no_show`. */
    public function update(Request $request, int $id, BookingCancellation $cancellation): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(self::TRANSITIONS))]]);

        $booking = $request->user()->bookings()->findOrFail($id);

        if (! in_array($booking->status, self::TRANSITIONS[$data['status']], true)) {
            throw ValidationException::withMessages([
                'status' => "Un rendez-vous « {$booking->status} » ne peut pas passer à « {$data['status']} »."]);
        }

        if (in_array($data['status'], [Booking::COMPLETED, Booking::NO_SHOW], true) && $booking->starts_at->isFuture()) {
            throw ValidationException::withMessages(['status' => "Le rendez-vous n'a pas encore eu lieu."]);
        }

        if ($data['status'] === Booking::CANCELLED_BY_PRO) {
            try {
                // Annulation par le professionnel : l'acompte payé est à rembourser au client.
                $cancellation->cancel($booking, BookingCancelled::BY_PRO);
            } catch (BookingNotCancellable $e) {
                throw ValidationException::withMessages(['status' => $e->getMessage()]);
            }
        } else {
            $booking->update(['status' => $data['status']]);
        }

        return response()->json($booking->load(['service:id,name,duration_min,price_xof,deposit_xof', 'customer:id,name,phone_whatsapp']));
    }

    /** @return list<string> */
    private function statuses(): array
    {
        return [
            Booking::PENDING_PAYMENT, Booking::CONFIRMED, Booking::CANCELLED_BY_CUSTOMER,
            Booking::CANCELLED_BY_PRO, Booking::COMPLETED, Booking::NO_SHOW, Booking::EXPIRED,
        ];
    }
}
