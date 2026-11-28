<?php

namespace Tests\Unit;

use App\Services\Otp\OtpSender;
use App\Services\Otp\OtpService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Tests\TestCase;

class OtpServiceTest extends TestCase
{
    private OtpService $otp;

    private object $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sender = new class implements OtpSender
        {
            public array $codes = [];

            public function send(string $phone, string $code): void
            {
                $this->codes[$phone] = $code;
            }
        };
        $this->otp = new OtpService($this->sender, new Repository(new ArrayStore));
    }

    private function wrong(string $code): string
    {
        return $code === '111111' ? '222222' : '111111';
    }

    public function test_code_has_six_digits_and_is_checked(): void
    {
        $this->otp->request('+2250700000001');
        $code = $this->sender->codes['+2250700000001'];

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertFalse($this->otp->check('+2250700000001', $this->wrong($code)));
        $this->assertTrue($this->otp->check('+2250700000001', $code));
    }

    public function test_consumed_code_is_no_longer_valid(): void
    {
        $this->otp->request('+2250700000001');
        $code = $this->sender->codes['+2250700000001'];

        $this->otp->consume('+2250700000001');

        $this->assertFalse($this->otp->check('+2250700000001', $code));
    }

    public function test_code_is_blocked_after_max_attempts(): void
    {
        $this->otp->request('+2250700000001');
        $code = $this->sender->codes['+2250700000001'];

        for ($i = 0; $i < OtpService::MAX_ATTEMPTS; $i++) {
            $this->assertFalse($this->otp->check('+2250700000001', $this->wrong($code)));
        }

        $this->assertFalse($this->otp->check('+2250700000001', $code));
    }

    public function test_requesting_a_new_code_does_not_reset_attempts(): void
    {
        $this->otp->request('+2250700000001');
        for ($i = 0; $i < OtpService::MAX_ATTEMPTS; $i++) {
            $this->otp->check('+2250700000001', '000000');
        }

        $this->otp->request('+2250700000001');
        $fresh = $this->sender->codes['+2250700000001'];

        $this->assertFalse($this->otp->check('+2250700000001', $fresh));
    }
}
