<?php

namespace App\Messaging;

use App\Jobs\SendReminderJob;
use App\Models\Booking;
use App\Models\Reminder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Crée, annule et recrée les lignes `reminders` (règle métier n°5) : confirmation et rappels J-1 / H-2
 * à la confirmation, annulés ou recréés si le rendez-vous est annulé ou déplacé. WhatsApp d'abord.
 */
class ReminderPlanner
{
    /** À la confirmation (ou au report) : confirmation au client, alerte au professionnel, rappels J-1 et H-2. */
    public function planConfirmed(Booking $booking, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $start = CarbonImmutable::instance($booking->starts_at);

        $plan = [
            'confirmation' => $now,
            'pro_new_booking' => $now,
            'reminder_d1' => $start->subHours(config('messaging.reminder_d1_hours')),
            'reminder_h2' => $start->subHours(config('messaging.reminder_h2_hours')),
        ];

        foreach ($plan as $kind => $at) {
            // Un rappel déjà passé n'a plus de sens (rendez-vous pris moins de 24 h à l'avance : pas de J-1).
            if (in_array($kind, ['reminder_d1', 'reminder_h2'], true) && $at <= $now) {
                continue;
            }
            $this->schedule($booking, $kind, $at);
        }
    }

    /** Annule les messages encore en attente (rendez-vous annulé ou déplacé). */
    public function cancelPending(Booking $booking): int
    {
        return Reminder::where('booking_id', $booking->id)->where('status', 'scheduled')
            ->update(['status' => 'cancelled', 'error' => 'Rendez-vous annulé ou déplacé']);
    }

    /** Annulation : prévient l'autre partie (le professionnel si le client annule, et inversement). */
    public function planCancellation(Booking $booking, string $by): void
    {
        $this->cancelPending($booking);
        $this->schedule($booking, 'cancellation', CarbonImmutable::now());
    }

    /** Créneau non payé libéré : lien pour reprendre la réservation. */
    public function planPaymentExpired(Booking $booking): void
    {
        $this->schedule($booking, 'payment_expired', CarbonImmutable::now());
    }

    /**
     * Repli : le message WhatsApp n'est pas livré (échec, ou aucun statut après le délai) -> même
     * message par SMS, immédiatement. Une seule fois par message.
     */
    public function fallbackToSms(Reminder $whatsapp): ?Reminder
    {
        if ($whatsapp->channel !== 'whatsapp') {
            return null;
        }

        $reminder = $this->schedule($whatsapp->booking()->firstOrFail(), $whatsapp->kind, CarbonImmutable::now(), 'sms', $whatsapp->scheduled_at);

        return $reminder;
    }

    /**
     * Crée la ligne si aucun message identique n'attend déjà d'être envoyé, puis le met en file d'envoi
     * s'il est dû. Les lignes déjà envoyées ne bloquent pas : un report renvoie une confirmation.
     */
    private function schedule(Booking $booking, string $kind, CarbonImmutable $at, string $channel = 'whatsapp', $sameAs = null): ?Reminder
    {
        return DB::transaction(function () use ($booking, $kind, $at, $channel, $sameAs) {
            $exists = Reminder::where('booking_id', $booking->id)->where('kind', $kind)->where('channel', $channel)
                ->where(fn ($q) => $channel === 'sms'
                    // Repli SMS : une seule fois par message d'origine (même heure prévue), quel que soit son état.
                    ? $q->where('scheduled_at', $sameAs)->orWhere('status', 'scheduled')
                    : $q->where('status', 'scheduled'))
                ->exists();

            if ($exists) {
                return null;
            }

            $reminder = Reminder::create([
                'booking_id' => $booking->id, 'channel' => $channel, 'kind' => $kind,
                'scheduled_at' => $channel === 'sms' && $sameAs ? $sameAs : $at, 'status' => 'scheduled',
            ]);

            // Dû maintenant : envoi tout de suite par la file ; sinon la tâche planifiée s'en chargera à l'heure.
            if ($at <= CarbonImmutable::now()) {
                SendReminderJob::dispatch($reminder->id)->afterCommit();
            }

            return $reminder;
        });
    }
}
