<?php

namespace App\Console\Commands;

use App\Messaging\SmsFallback;
use Illuminate\Console\Command;

class SmsFallbackCommand extends Command
{
    protected $signature = 'reminders:sms-fallback';

    protected $description = 'Bascule en SMS les messages WhatsApp restés sans statut de livraison';

    public function handle(SmsFallback $fallback): int
    {
        $this->info($fallback->run().' SMS de repli créé(s).');

        return self::SUCCESS;
    }
}
