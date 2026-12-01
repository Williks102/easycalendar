<?php

namespace App\Messaging;

use App\Models\Booking;
use App\Models\Reminder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Envoie un rappel dû, une seule fois même si la tâche tourne deux fois : la ligne est verrouillée
 * (les autres exécutions la sautent) et seul un rappel `scheduled` est envoyé.
 */
class ReminderSender
{
    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const SKIPPED = 'skipped';

    public function __construct(private MessagingManager $messaging, private MessageComposer $composer, private ReminderPlanner $planner) {}

    /** @return string SENT, FAILED, CANCELLED ou SKIPPED (déjà traité, pas encore dû, ou pris par une autre exécution) */
    public function deliver(int $reminderId, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();
        $failedWhatsApp = null;

        $outcome = DB::transaction(function () use ($reminderId, $now, &$failedWhatsApp) {
            $reminder = Reminder::whereKey($reminderId)->where('status', 'scheduled')->where('scheduled_at', '<=', $now)
                ->lock('for update skip locked')->first();

            if (! $reminder) {
                return self::SKIPPED;
            }

            if ($why = $this->obsolete($reminder, $now)) {
                $reminder->update(['status' => 'cancelled', 'error' => $why]);

                return self::CANCELLED;
            }

            try {
                $message = $this->composer->compose($reminder);
                $providerId = $reminder->channel === 'whatsapp'
                    ? $this->messaging->whatsapp()->send($message->to, $message->template, $message->params, $message->text)
                    : $this->messaging->sms()->send($message->to, $message->text);
            } catch (\Throwable $e) {
                Log::warning('Envoi de message impossible', ['reminder' => $reminder->id, 'channel' => $reminder->channel, 'error' => $e->getMessage()]);
                $reminder->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
                $failedWhatsApp = $reminder->channel === 'whatsapp' ? $reminder : null;

                return self::FAILED;
            }

            $reminder->update(['status' => 'sent', 'sent_at' => $now, 'provider_message_id' => $providerId, 'error' => null]);

            return self::SENT;
        });

        // Échec WhatsApp : repli SMS immédiat (hors de la transaction qui a verrouillé la ligne).
        if ($failedWhatsApp) {
            $this->planner->fallbackToSms($failedWhatsApp);
        }

        return $outcome;
    }

    /** Raison pour laquelle le message n'a plus lieu d'être envoyé, ou null. */
    private function obsolete(Reminder $reminder, CarbonImmutable $now): ?string
    {
        $booking = $reminder->booking()->first();
        if (! $booking) {
            return 'Rendez-vous introuvable';
        }

        return match ($reminder->kind) {
            'cancellation' => in_array($booking->status, [Booking::CANCELLED_BY_CUSTOMER, Booking::CANCELLED_BY_PRO], true) ? null : "Le rendez-vous n'est plus annulé",
            // Un paiement tardif a pu sauver le rendez-vous entre-temps.
            'payment_expired' => $booking->status === Booking::EXPIRED ? null : "Le rendez-vous n'est plus expiré",
            default => match (true) {
                $booking->status !== Booking::CONFIRMED => "Le rendez-vous n'est plus confirmé",
                CarbonImmutable::instance($booking->starts_at) <= $now => 'Le rendez-vous est passé',
                default => null,
            },
        };
    }
}
