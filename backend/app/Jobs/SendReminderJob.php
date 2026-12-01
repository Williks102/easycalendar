<?php

namespace App\Jobs;

use App\Messaging\ReminderSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Envoie un message tout de suite par la file (confirmation, annulation…). La tâche planifiée rattrape les oublis. */
class SendReminderJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $reminderId) {}

    public function handle(ReminderSender $sender): void
    {
        $sender->deliver($this->reminderId);
    }
}
