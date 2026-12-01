<?php

namespace App\Services\Booking;

use App\Models\AvailabilityException;
use App\Models\Booking;
use App\Models\Professional;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Calcul des créneaux libres d'un service pour un jour (règles de docs/SPEC.md, section 4).
 *
 * Un créneau occupe [début, début + durée + tampon) : c'est exactement l'intervalle
 * [starts_at, blocked_until) que la contrainte bookings_no_overlap protège en base.
 */
class SlotCalculator
{
    /**
     * @param  int|null  $ignoreBookingId  rendez-vous à ne pas compter comme occupé (celui qu'on déplace)
     * @return list<CarbonImmutable> Débuts des créneaux libres, en UTC, triés.
     */
    public function freeSlots(Professional $pro, Service $service, string $date, ?CarbonInterface $now = null, ?int $ignoreBookingId = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $slots = $this->scheduledSlots($pro, $service, $date, $now);

        if ($slots === []) {
            return [];
        }

        $busy = $this->busyIntervals($pro, $slots[0], end($slots)->addMinutes($this->occupied($service)), $now, $ignoreBookingId);

        return array_values(array_filter($slots, function (CarbonImmutable $start) use ($service, $busy) {
            $end = $start->addMinutes($this->occupied($service));
            foreach ($busy as [$busyStart, $busyEnd]) {
                if ($start < $busyEnd && $end > $busyStart) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Créneaux prévus par les horaires, sans tenir compte des rendez-vous existants :
     * horaires du jour (ou exception), pas fixe, durée qui tient dans la plage,
     * ni passé ni sous le délai minimum de réservation.
     *
     * @return list<CarbonImmutable>
     */
    public function scheduledSlots(Professional $pro, Service $service, string $date, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $tz = $pro->timezone;
        $day = CarbonImmutable::createFromFormat('Y-m-d', $date, $tz)->startOfDay();
        $earliest = $now->addHours(config('booking.min_notice_hours'));
        $step = config('booking.slot_step_min');

        $slots = [];
        foreach ($this->ranges($pro, $day) as [$from, $to]) {
            $rangeStart = $this->atTime($day, $from);
            $rangeEnd = $this->atTime($day, $to);

            for ($start = $rangeStart; $start->addMinutes($service->duration_min) <= $rangeEnd; $start = $start->addMinutes($step)) {
                if ($start >= $earliest) {
                    $slots[] = $start->utc();
                }
            }
        }

        usort($slots, fn ($a, $b) => $a <=> $b);

        return $slots;
    }

    /** Durée pendant laquelle un rendez-vous de ce service bloque le professionnel. */
    public function occupied(Service $service): int
    {
        return $service->duration_min + $service->buffer_min;
    }

    /**
     * Plages horaires du jour : l'exception du jour si elle existe (fermé ou horaires
     * spéciaux), sinon les règles du jour de la semaine (0 = lundi ... 6 = dimanche).
     *
     * @return list<array{0: string, 1: string}>
     */
    private function ranges(Professional $pro, CarbonImmutable $day): array
    {
        $exception = $pro->availabilityExceptions()->whereDate('date', $day->toDateString())->first();

        if ($exception) {
            return $exception->type === AvailabilityException::TYPE_CLOSED
                ? []
                : [[$exception->start_time, $exception->end_time]];
        }

        return $pro->availabilityRules()
            ->where('weekday', $day->dayOfWeekIso - 1)
            ->orderBy('start_time')
            ->get()
            ->map(fn ($rule) => [$rule->start_time, $rule->end_time])
            ->all();
    }

    private function atTime(CarbonImmutable $day, string $time): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $day->setTime($h, $m);
    }

    /**
     * Intervalles [début, fin) occupés dans la fenêtre : rendez-vous confirmés et
     * rendez-vous en attente de paiement dont la retenue n'est pas expirée.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function busyIntervals(Professional $pro, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now, ?int $ignoreBookingId = null): array
    {
        return Booking::query()
            ->where('professional_id', $pro->id)
            ->when($ignoreBookingId, fn ($q) => $q->where('id', '!=', $ignoreBookingId))
            ->where('starts_at', '<', $to)
            ->where('blocked_until', '>', $from)
            ->where(function ($q) use ($now) {
                $q->where('status', Booking::CONFIRMED)
                    ->orWhere(fn ($q) => $q->where('status', Booking::PENDING_PAYMENT)->where('hold_expires_at', '>', $now));
            })
            ->get(['starts_at', 'blocked_until'])
            ->map(fn ($b) => [CarbonImmutable::instance($b->starts_at), CarbonImmutable::instance($b->blocked_until)])
            ->all();
    }
}
