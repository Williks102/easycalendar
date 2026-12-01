<?php

namespace App\Messaging;

use App\Models\Reminder;
use Carbon\CarbonImmutable;

/**
 * Repli SMS : un message WhatsApp resté sans statut de livraison au bout de N minutes
 * (config messaging.sms_fallback_after_minutes) part par SMS. Planifié chaque minute.
 */
class SmsFallback
{
    public function __construct(private ReminderPlanner $planner) {}

    /** @return int nombre de SMS de repli créés */
    public function run(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $created = 0;

        Reminder::where('channel', 'whatsapp')
            // « sent » : envoyé mais ni livré ni échoué ; « failed » : au cas où le repli immédiat aurait été manqué.
            ->whereIn('status', ['sent', 'failed'])
            ->where(fn ($q) => $q->where('status', 'failed')->orWhere('sent_at', '<=', $now->subMinutes(config('messaging.sms_fallback_after_minutes'))))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('reminders as r2')
                ->whereColumn('r2.booking_id', 'reminders.booking_id')->whereColumn('r2.kind', 'reminders.kind')
                ->where('r2.channel', 'sms')->whereColumn('r2.scheduled_at', 'reminders.scheduled_at'))
            ->orderBy('id')
            ->each(function (Reminder $whatsapp) use (&$created) {
                if ($this->planner->fallbackToSms($whatsapp)) {
                    $created++;
                }
            });

        return $created;
    }
}
