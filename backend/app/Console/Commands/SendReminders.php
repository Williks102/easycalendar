<?php

namespace App\Console\Commands;

use App\Messaging\ReminderSender;
use App\Models\Reminder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class SendReminders extends Command
{
    protected $signature = 'reminders:send';

    protected $description = "Envoie les messages dont l'heure est passée (rappels J-1 et H-2, rattrapage)";

    public function handle(ReminderSender $sender): int
    {
        $now = CarbonImmutable::now();
        $counts = [];

        Reminder::where('status', 'scheduled')->where('scheduled_at', '<=', $now)->orderBy('scheduled_at')->pluck('id')
            ->each(function (int $id) use ($sender, &$counts) {
                $outcome = $sender->deliver($id);
                $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            });

        $this->info(json_encode($counts) === '[]' ? 'Aucun message à envoyer.' : 'Messages : '.json_encode($counts, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
