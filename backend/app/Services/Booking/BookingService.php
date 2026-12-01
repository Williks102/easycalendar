<?php

namespace App\Services\Booking;

use App\Events\BookingConfirmed;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Service;
use App\Payments\CheckoutService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class BookingService
{
    /** Code SQLSTATE d'une violation de contrainte d'exclusion (bookings_no_overlap). */
    private const EXCLUSION_VIOLATION = '23P01';

    public function __construct(private SlotCalculator $slots, private BookingExpirer $expirer, private CheckoutService $checkout) {}

    /**
     * Crée un rendez-vous `pending_payment` retenu pendant booking.hold_minutes.
     *
     * Tout se passe dans une transaction qui verrouille la ligne du professionnel,
     * libère ses retenues périmées, revérifie la disponibilité puis insère. La contrainte
     * bookings_no_overlap reste le dernier garde-fou si deux requêtes passent ensemble.
     *
     * Sans acompte (deposit_xof = 0), il n'y a rien à payer : le rendez-vous est confirmé tout de suite.
     * Sinon la ligne de paiement `pending` est créée dans la même transaction : l'appel au
     * fournisseur se fait ensuite, hors transaction (voir CheckoutService::charge).
     *
     * @param  array{name: string, phone: string}  $customer
     * @param  string|null  $operator  opérateur mobile money, obligatoire s'il y a un acompte
     *
     * @throws SlotUnavailableException créneau pris (409)
     * @throws ValidationException créneau hors horaires ou trop proche (422)
     */
    public function create(Professional $pro, Service $service, CarbonImmutable $startsAt, array $customer, ?string $operator = null): Booking
    {
        if ($service->deposit_xof > 0 && $operator === null) {
            throw new InvalidArgumentException("L'opérateur est obligatoire quand le service demande un acompte.");
        }

        try {
            $booking = DB::transaction(function () use ($pro, $service, $startsAt, $customer, $operator) {
                Professional::whereKey($pro->id)->lockForUpdate()->first();

                $now = CarbonImmutable::now();
                $this->releaseExpiredHolds($pro, $now);
                $this->assertSlotIsFree($pro, $service, $startsAt, $now);

                $endsAt = $startsAt->addMinutes($service->duration_min);

                $free = $service->deposit_xof === 0;

                $booking = Booking::create([
                    'professional_id' => $pro->id,
                    'service_id' => $service->id,
                    'customer_id' => $this->customer($customer)->id,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'blocked_until' => $endsAt->addMinutes($service->buffer_min),
                    'status' => $free ? Booking::CONFIRMED : Booking::PENDING_PAYMENT,
                    'hold_expires_at' => $free ? null : $now->addMinutes(config('booking.hold_minutes')),
                    'cancel_token' => bin2hex(random_bytes(32)),
                    'source' => 'public_page',
                ]);

                if (! $free) {
                    $this->checkout->newPayment($booking->setRelation('service', $service), $operator);
                }

                return $booking;
            });

            if ($booking->status === Booking::CONFIRMED) {
                event(new BookingConfirmed($booking));
            }

            return $booking;
        } catch (QueryException $e) {
            if ($e->getCode() === self::EXCLUSION_VIOLATION) {
                throw new SlotUnavailableException('Ce créneau vient d\'être pris.', 0, $e);
            }

            throw $e;
        }
    }

    /**
     * La contrainte d'exclusion ignore hold_expires_at : sans ce nettoyage, un créneau
     * abandonné resterait bloqué jusqu'au passage de la tâche d'expiration (docs/DATABASE.md).
     */
    private function releaseExpiredHolds(Professional $pro, CarbonImmutable $now): void
    {
        $this->expirer->expireDue($now, $pro->id);
    }

    private function assertSlotIsFree(Professional $pro, Service $service, CarbonImmutable $startsAt, CarbonImmutable $now): void
    {
        $date = $startsAt->setTimezone($pro->timezone)->toDateString();

        $scheduled = $this->contains($this->slots->scheduledSlots($pro, $service, $date, $now), $startsAt);
        if (! $scheduled) {
            throw ValidationException::withMessages(['starts_at' => "Ce créneau n'est pas proposé."]);
        }

        if (! $this->contains($this->slots->freeSlots($pro, $service, $date, $now), $startsAt)) {
            throw new SlotUnavailableException('Ce créneau vient d\'être pris.');
        }
    }

    /** @param  list<CarbonImmutable>  $slots */
    private function contains(array $slots, CarbonImmutable $startsAt): bool
    {
        foreach ($slots as $slot) {
            if ($slot->equalTo($startsAt)) {
                return true;
            }
        }

        return false;
    }

    /** Réutilise le client ayant ce numéro WhatsApp (le nom saisi le plus récent est conservé). */
    private function customer(array $data): Customer
    {
        $customer = Customer::where('phone_whatsapp', $data['phone'])->first();

        if ($customer) {
            $customer->update(['name' => $data['name']]);

            return $customer;
        }

        return Customer::create(['name' => $data['name'], 'phone_whatsapp' => $data['phone']]);
    }
}
