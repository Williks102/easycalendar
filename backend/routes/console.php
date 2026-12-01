<?php

use Illuminate\Support\Facades\Schedule;

// Supprime les jetons Sanctum expirés depuis plus de 24 h.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Libère les créneaux non payés au bout de 10 minutes (règle métier n°2).
Schedule::command('bookings:expire')->everyMinute()->withoutOverlapping();

// Réconciliation des paiements dont le webhook aurait été perdu (règle métier n°4).
Schedule::command('payments:reconcile')->everyFiveMinutes()->withoutOverlapping();
