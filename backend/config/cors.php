<?php

return [
    // L'API est appelée par le navigateur depuis le frontend Next.js (autre origine).
    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    // Origines autorisées, séparées par des virgules (FRONTEND_URL). Jamais « * » : l'API porte des jetons.
    'allowed_origins' => array_filter(array_map('trim', explode(',', (string) env('FRONTEND_URL', 'http://localhost:3000')))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Content-Type', 'Authorization', 'Accept', 'X-Requested-With'],

    'exposed_headers' => [],

    'max_age' => 600,

    // Authentification par jeton (Authorization: Bearer) : pas de cookies inter-origines.
    'supports_credentials' => false,
];
