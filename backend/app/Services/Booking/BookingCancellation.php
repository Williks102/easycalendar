<?php

namespace App\Services\Booking;

use App\Events\BookingCancelled;
use App\Events\PaymentRefundDue;
use App\Models\Booking;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Annulation d'un rendez-vous et sort de l'acompte (docs/SPEC.md, section 4) :
 * annulation par le professionnel -> remboursé ; par le client plus de 24 h avant -> remboursé ;
 * par le client moins de 24 h avant -> conservé. Remboursements manuels en V1 :
 * on marque le paiement `refund_due`, l'administrateur rembourse puis le marque `refunded`.
 */
class BookingCancellation
{
    public const REFUND_DUE = 'refund_due';

    public const DEPOSIT_KEPT = 'deposit_kept';

    public const NO_DEPOSIT = 'no_deposit';

    /**
     * @param  string  $by  BookingCancelled::BY_PRO ou BookingCancelled::BY_CUSTOMER
     * @return string REFUND_DUE, DEPOSIT_KEPT ou NO_DEPOSIT
     *
     * @throws BookingNotCancellable si le rendez-vous n'est plus annulable
     */
    public function cancel(Booking $booking, string $by, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();
        $refunds = [];

        $outcome = DB::transaction(function () use ($booking, $by, $now, &$refunds) {
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, Booking::ACTIVE_STATUSES, true)) {
                throw new BookingNotCancellable("Un rendez-vous « {$locked->status} » ne peut pas être annulé.");
            }
            if ($by === BookingCancelled::BY_CUSTOMER && $locked->starts_at <= $now) {
                throw new BookingNotCancellable('Le rendez-vous a déjà commencé.');
            }

            $locked->update(['status' => $by === BookingCancelled::BY_PRO ? Booking::CANCELLED_BY_PRO : Booking::CANCELLED_BY_CUSTOMER]);
            $booking->setRawAttributes($locked->getAttributes(), true);

            $paid = $locked->payments()->where('status', Payment::SUCCEEDED)->lockForUpdate()->get();
            if ($paid->isEmpty()) {
                return self::NO_DEPOSIT;
            }

            if ($this->depositIsRefunded($locked, $by, $now)) {
                foreach ($paid as $payment) {
                    $payment->update(['status' => Payment::REFUND_DUE]);
                    $refunds[] = $payment;
                }

                return self::REFUND_DUE;
            }

            return self::DEPOSIT_KEPT;
        });

        event(new BookingCancelled($booking, $by));
        foreach ($refunds as $payment) {
            event(new PaymentRefundDue($payment));
        }

        return $outcome;
    }

    /** Le client est remboursé si le professionnel annule, ou s'il annule assez tôt. */
    public function depositIsRefunded(Booking $booking, string $by, ?CarbonImmutable $now = null): bool
    {
        if ($by === BookingCancelled::BY_PRO) {
            return true;
        }

        return $this->isFreeCancellation($booking, $now);
    }

    /** Annulation ou report gratuit : plus de `booking.free_cancellation_hours` heures avant le rendez-vous. */
    public function isFreeCancellation(Booking $booking, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        return $booking->starts_at >= $now->addHours(config('booking.free_cancellation_hours'));
    }
}
