<?php

namespace App\Messaging;

/** SMS de secours (et, plus tard, codes OTP). Fournisseur à choisir (décision 5). */
interface SmsProvider
{
    /**
     * @param  string  $to  numéro E.164
     * @return string|null identifiant du message chez le fournisseur, s'il en renvoie un
     *
     * @throws MessageSendException
     */
    public function send(string $to, string $text): ?string;
}
