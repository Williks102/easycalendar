<?php

namespace App\Payments;

use RuntimeException;

/** Le fournisseur de paiement a refusé la demande ou ne répond pas. */
class PaymentProviderException extends RuntimeException {}
