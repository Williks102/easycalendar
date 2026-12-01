<?php

namespace App\Events;

use App\Models\Payment;

class PaymentRefundDue
{
    public function __construct(public readonly Payment $payment) {}
}
