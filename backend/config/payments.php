<?php

use App\Payments\FakePaymentProvider;

return [
    // Fournisseur utilisé pour les nouveaux paiements. L'agrégateur n'est pas encore choisi
    // (docs/DECISIONS.md, décision 1) : « fake » est un simulateur de développement, refusé en production.
    'default' => env('PAYMENT_PROVIDER', 'fake'),

    // Nom -> classe implémentant App\Payments\PaymentProvider. Brancher l'agrégateur retenu = ajouter une ligne.
    'providers' => [
        'fake' => FakePaymentProvider::class,
    ],

    'fake' => [
        // Secret HMAC des webhooks simulés. Sans valeur, le fournisseur factice refuse tout webhook.
        'webhook_secret' => env('PAYMENT_FAKE_WEBHOOK_SECRET'),
    ],

    // Adresses IP autorisées à appeler /webhooks/payments/{provider}, par fournisseur (liste vide : pas de filtre).
    // La signature reste obligatoire dans tous les cas.
    'webhook_allowed_ips' => [
        // 'nom-du-fournisseur' => ['203.0.113.10'],
    ],

    // Un paiement resté « pending » plus longtemps que cela est abandonné (passé à « failed »)
    // après une dernière interrogation du fournisseur.
    'abandon_after_hours' => 24,

    // Les paiements « pending » plus récents que cela ne sont pas interrogés : on laisse sa chance au webhook.
    'reconcile_min_age_minutes' => 2,
];
