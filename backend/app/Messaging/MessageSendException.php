<?php

namespace App\Messaging;

use RuntimeException;

/** Le fournisseur de messages a refusé l'envoi ou ne répond pas. */
class MessageSendException extends RuntimeException {}
