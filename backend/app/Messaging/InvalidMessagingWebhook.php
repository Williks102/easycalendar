<?php

namespace App\Messaging;

use RuntimeException;

/** Webhook de statut rejeté : signature absente ou fausse, secret non configuré, contenu illisible. L'API répond 400. */
class InvalidMessagingWebhook extends RuntimeException {}
