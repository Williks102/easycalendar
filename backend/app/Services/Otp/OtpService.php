<?php

namespace App\Services\Otp;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Hash;

/**
 * Codes OTP à 6 chiffres, valables 10 minutes, à usage unique.
 *
 * Le nombre d'essais est compté par un incrément atomique sur une clé séparée :
 * des essais en parallèle ne peuvent pas dépasser MAX_ATTEMPTS, et redemander un code
 * ne remet pas le compteur à zéro avant la fin de la fenêtre.
 */
class OtpService
{
    public const TTL_SECONDS = 600;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private OtpSender $sender, private Cache $cache) {}

    public function request(string $phone): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $this->cache->put($this->codeKey($phone), Hash::make($code), self::TTL_SECONDS);
        // add() n'écrase pas un compteur existant : la fenêtre d'essais court depuis la première demande.
        $this->cache->add($this->attemptsKey($phone), 0, self::TTL_SECONDS);

        $this->sender->send($phone, $code);
    }

    /** Vérifie le code sans le consommer. Chaque appel compte comme un essai. */
    public function check(string $phone, string $code): bool
    {
        $hash = $this->cache->get($this->codeKey($phone));
        if (! $hash) {
            return false;
        }

        $this->cache->add($this->attemptsKey($phone), 0, self::TTL_SECONDS);
        $attempts = $this->cache->increment($this->attemptsKey($phone));

        if ($attempts > self::MAX_ATTEMPTS) {
            $this->cache->forget($this->codeKey($phone));

            return false;
        }

        return Hash::check($code, $hash);
    }

    /** Rend le code inutilisable après une vérification réussie. */
    public function consume(string $phone): void
    {
        $this->cache->forget($this->codeKey($phone));
        $this->cache->forget($this->attemptsKey($phone));
    }

    /** Verrou par numéro, pour sérialiser les vérifications concurrentes (double appui). */
    public function lock(string $phone, callable $callback): mixed
    {
        return $this->cache->lock('otp-lock:'.$phone, 10)->block(5, $callback);
    }

    private function codeKey(string $phone): string
    {
        return 'otp:code:'.$phone;
    }

    private function attemptsKey(string $phone): string
    {
        return 'otp:attempts:'.$phone;
    }
}
