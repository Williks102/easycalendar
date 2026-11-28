<?php

use Illuminate\Support\Facades\Schedule;

// Supprime les jetons Sanctum expirés depuis plus de 24 h.
Schedule::command('sanctum:prune-expired --hours=24')->daily();
