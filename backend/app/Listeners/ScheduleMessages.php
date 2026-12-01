<?php

namespace App\Listeners;

use App\Events\BookingCancelled;
use App\Events\BookingConfirmed;
use App\Events\BookingExpired;
use App\Events\BookingRescheduled;
use App\Messaging\ReminderPlanner;
use Illuminate\Support\Facades\Log;

/**
 * Traduit les événements métier en messages à envoyer. Une panne ici ne doit jamais faire échouer
 * le paiement, l'annulation ou la réservation qui l'a déclenchée : on journalise et on continue.
 */
class ScheduleMessages
{
    public function __construct(private ReminderPlanner $planner) {}

    public function onConfirmed(BookingConfirmed $event): void
    {
        $this->safely(fn () => $this->planner->planConfirmed($event->booking), $event);
    }

    public function onRescheduled(BookingRescheduled $event): void
    {
        // Rappels du créneau précédent annulés, puis recréés pour le nouveau.
        $this->safely(function () use ($event) {
            $this->planner->cancelPending($event->booking);
            $this->planner->planConfirmed($event->booking);
        }, $event);
    }

    public function onCancelled(BookingCancelled $event): void
    {
        $this->safely(fn () => $this->planner->planCancellation($event->booking, $event->by), $event);
    }

    public function onExpired(BookingExpired $event): void
    {
        $this->safely(fn () => $this->planner->planPaymentExpired($event->booking), $event);
    }

    private function safely(callable $action, object $event): void
    {
        try {
            $action();
        } catch (\Throwable $e) {
            Log::error('Planification des messages impossible', ['event' => $event::class, 'error' => $e->getMessage()]);
        }
    }
}
