<?php

namespace App\Payments;

use RuntimeException;

/** Webhook rejeté : signature absente, fausse ou secret non configuré. L'API répond 400. */
class InvalidWebhookSignature extends RuntimeException {}
