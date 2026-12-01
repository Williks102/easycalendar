<?php

/*
 | Messages de validation en français (les textes affichés à l'utilisateur sont en français,
 | voir CLAUDE.md). Couvre les règles utilisées par l'API ; en ajouter ici quand une nouvelle
 | règle est employée : sans traduction, Laravel renverrait la clé brute (« validation.xxx »).
 */

return [
    'array' => ':Attribute doit être une liste.',
    'after' => ':Attribute doit être postérieur à :date.',
    'after_or_equal' => ':Attribute doit être identique ou postérieur à :date.',
    'between' => [
        'array' => ':Attribute doit contenir entre :min et :max éléments.',
        'numeric' => ':Attribute doit être compris entre :min et :max.',
        'string' => ':Attribute doit contenir entre :min et :max caractères.',
    ],
    'boolean' => ':Attribute doit être vrai ou faux.',
    'date' => ":Attribute n'est pas une date valide.",
    'date_format' => ':Attribute ne correspond pas au format attendu (:format).',
    'digits' => ':Attribute doit contenir :digits chiffres.',
    'in' => ":Attribute n'est pas une valeur autorisée.",
    'integer' => ':Attribute doit être un nombre entier.',
    'max' => [
        'array' => ':Attribute ne peut pas contenir plus de :max éléments.',
        'numeric' => ':Attribute ne peut pas dépasser :max.',
        'string' => ':Attribute ne peut pas dépasser :max caractères.',
    ],
    'min' => [
        'array' => ':Attribute doit contenir au moins :min éléments.',
        'numeric' => ':Attribute doit être au moins égal à :min.',
        'string' => ':Attribute doit contenir au moins :min caractères.',
    ],
    'present' => ':Attribute doit être présent.',
    'regex' => ":Attribute n'a pas un format valide.",
    'required' => ':Attribute est obligatoire.',
    'required_if' => ':Attribute est obligatoire quand :other vaut :value.',
    'string' => ':Attribute doit être un texte.',
    'unique' => ':Attribute est déjà pris.',

    'attributes' => [
        'phone' => 'le numéro de téléphone',
        'code' => 'le code',
        'name' => 'le nom',
        'slug' => "l'identifiant de la page",
        'business_name' => "le nom de l'activité",
        'password' => 'le mot de passe',
        'address' => "l'adresse",
        'whatsapp_number' => 'le numéro WhatsApp',
        'payout_operator' => "l'opérateur de versement",
        'payout_phone' => 'le numéro de versement',
        'duration_min' => 'la durée',
        'price_xof' => 'le prix',
        'deposit_xof' => "l'acompte",
        'buffer_min' => 'le temps tampon',
        'is_active' => 'le statut actif',
        'service_id' => 'le service',
        'starts_at' => "l'heure de début",
        'date' => 'la date',
        'type' => 'le type',
        'start_time' => "l'heure de début",
        'end_time' => "l'heure de fin",
        'operator' => "l'opérateur",
        'status' => 'le statut',
        'from' => 'la date de début',
        'to' => 'la date de fin',
        'customer' => 'le client',
        'customer.name' => 'le nom du client',
        'customer.phone' => 'le numéro du client',
        'rules' => 'les horaires',
    ],
];
