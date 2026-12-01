<?php

namespace App\Messaging;

use Illuminate\Contracts\Container\Container;

/** Résout les fournisseurs WhatsApp et SMS selon config/messaging.php. */
class MessagingManager
{
    public function __construct(private Container $container) {}

    public function whatsapp(): WhatsAppProvider
    {
        return $this->resolve('whatsapp');
    }

    public function sms(): SmsProvider
    {
        return $this->resolve('sms');
    }

    private function resolve(string $channel): WhatsAppProvider|SmsProvider
    {
        $driver = config("messaging.$channel.driver");
        $class = config("messaging.$channel.drivers.$driver");

        if (! $class) {
            throw new MessageSendException("Fournisseur $channel inconnu : $driver");
        }

        return $this->container->make($class);
    }
}
