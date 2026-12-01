<?php

namespace App\Payments;

/** État d'un paiement vu par le fournisseur (pas celui de payments.status, qui a aussi refund_due / refunded). */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
