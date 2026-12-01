<?php

namespace App\Payments;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** Résout un fournisseur de paiement par son nom (config/payments.php). */
class PaymentManager
{
    public function __construct(private Container $container) {}

    public function defaultName(): string
    {
        return config('payments.default');
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, config('payments.providers'));
    }

    public function provider(?string $name = null): PaymentProvider
    {
        $name ??= $this->defaultName();
        $class = config("payments.providers.$name");

        if (! $class) {
            throw new InvalidArgumentException("Fournisseur de paiement inconnu : $name");
        }

        return $this->container->make($class);
    }
}
