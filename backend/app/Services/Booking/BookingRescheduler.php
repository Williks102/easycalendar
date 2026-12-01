<?php

namespace App\Services\Booking;

use App\Events\BookingRescheduled;
use App\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Report d'un rendez-vous par le client : plus de `booking.free_cancellation_hours` heures avant,
 * sur un créneau libre. Le rendez-vous et son acompte restent les mêmes : l'acompte est reporté
 * sur le nouveau créneau (docs/SPEC.md, section 4).
 */
class BookingRescheduler
{
    /** Code SQLSTATE d'une violation de contrainte d'exclusion (bookings_no_overlap). */
    private const EXCLUSION_VIOLATION = '23P01';

    public function __construct(private SlotCalculator $slots, private BookingCancellation $policy) {}

    /**
     * @throws BookingNotCancellable le rendez-vous n'est plus déplaçable (statut, ou moins de 24 h avant)
     * @throws SlotUnavailableException le nouveau créneau vient d'être pris
     * @throws ValidationException le nouveau créneau n'est pas proposé
     */
    public function reschedule(Booking $booking, CarbonImmutable $newStart, ?CarbonImmutable $now = null): Booking
    {
        $now ??= CarbonImmutable::now();

        try {
            $moved = DB::transaction(function () use ($booking, $newStart, $now) {
                // Même ordre de verrous que la réservation (professionnel puis rendez-vous) : pas d'interblocage.
                $pro = $booking->professional()->lockForUpdate()->firstOrFail();
                $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
                $service = $locked->service()->firstOrFail();

                if ($locked->status !== Booking::CONFIRMED) {
                    throw new BookingNotCancellable('Seul un rendez-vous confirmé peut être reporté.');
                }
                if (! $this->policy->isFreeCancellation($locked, $now)) {
                    throw new BookingNotCancellable('Le report n\'est possible que plus de '.config('booking.free_cancellation_hours').' h avant le rendez-vous.');
                }

                $date = $newStart->setTimezone($pro->timezone)->toDateString();
                $offered = fn (array $slots) => collect($slots)->contains(fn ($s) => $s->equalTo($newStart));

                if (! $offered($this->slots->scheduledSlots($pro, $service, $date, $now))) {
                    throw ValidationException::withMessages(['starts_at' => "Ce créneau n'est pas proposé."]);
                }
                if (! $offered($this->slots->freeSlots($pro, $service, $date, $now, $locked->id))) {
                    throw new SlotUnavailableException('Ce créneau vient d\'être pris.');
                }

                $endsAt = $newStart->addMinutes($service->duration_min);
                $locked->update(['starts_at' => $newStart, 'ends_at' => $endsAt, 'blocked_until' => $endsAt->addMinutes($service->buffer_min)]);

                return $locked;
            });
        } catch (QueryException $e) {
            if ($e->getCode() === self::EXCLUSION_VIOLATION) {
                throw new SlotUnavailableException('Ce créneau vient d\'être pris.', 0, $e);
            }

            throw $e;
        }

        event(new BookingRescheduled($moved));

        return $moved;
    }
}
