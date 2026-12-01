<?php

return [
    // Pas des créneaux proposés, en minutes (15 ou 30). Décision 10 de docs/DECISIONS.md : 30 min proposé.
    'slot_step_min' => (int) env('BOOKING_SLOT_STEP_MIN', 30),

    // Délai minimum de réservation, en heures avant le rendez-vous (décision 10 : 2 h proposé).
    'min_notice_hours' => (int) env('BOOKING_MIN_NOTICE_HOURS', 2),

    // Durée pendant laquelle un créneau non payé reste retenu, en minutes.
    'hold_minutes' => 10,

    // Identifiants de page interdits : routes du frontend (/dashboard…) et noms techniques.
    // À compléter à chaque nouvelle route de premier niveau dans frontend/src/app.
    'reserved_slugs' => [
        'dashboard', 'login', 'logout', 'register', 'admin', 'api', 'public', 'static', 'assets',
        'favicon', 'robots', 'sitemap', 'manifest', 'sw', 'health', 'up', 'next', 'app', 'www',
        'bookings', 'rdv', 'paiement', 'webhooks', 'dev',
    ],

    // Annulation ou report gratuit par le client : plus de N heures avant le rendez-vous
    // (décision 11 de docs/DECISIONS.md : 24 h proposé ; pas encore réglable par professionnel).
    'free_cancellation_hours' => (int) env('BOOKING_FREE_CANCELLATION_HOURS', 24),

    // Les créneaux ne sont proposés que pour les N prochains jours.
    'max_days_ahead' => 90,
];
