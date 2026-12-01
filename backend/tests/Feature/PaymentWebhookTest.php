<?php

namespace Tests\Feature;

use App\Events\BookingConfirmed;
use App\Events\PaymentRefundDue;
use App\Models\Booking;
use App\Models\Payment;
use App\Payments\FakePaymentProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreatesBookings;
use Tests\TestCase;

/** Règle métier n°3 : webhooks idempotents, signature vérifiée avant tout traitement, contenu brut conservé. */
class PaymentWebhookTest extends TestCase
{
    use CreatesBookings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookings();
    }

    private function webhook(array $payload, ?string $signature = null, string $provider = 'fake')
    {
        $body = json_encode($payload);
        $signature ??= FakePaymentProvider::sign($body, 'test-secret');

        return $this->call('POST', "/api/v1/webhooks/payments/$provider", [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_FAKE_SIGNATURE' => $signature,
        ], $body);
    }

    private function succeeded(string $ref = 'fake_ref_1', int $amount = 3000): array
    {
        return ['provider_ref' => $ref, 'status' => 'succeeded', 'amount_xof' => $amount];
    }

    public function test_valid_webhook_confirms_the_booking(): void
    {
        Event::fake([BookingConfirmed::class]);
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);

        $this->webhook($this->succeeded())->assertOk();

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertNull($booking->fresh()->hold_expires_at);
        $payment->refresh();
        $this->assertSame('succeeded', $payment->status);
        $this->assertNotNull($payment->paid_at);
        Event::assertDispatchedTimes(BookingConfirmed::class, 1);
    }

    public function test_same_webhook_twice_confirms_only_once(): void
    {
        Event::fake([BookingConfirmed::class, PaymentRefundDue::class]);
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);

        $this->webhook($this->succeeded())->assertOk();
        $this->webhook($this->succeeded())->assertOk(); // doublon : 200, pas d'erreur

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('succeeded', $payment->fresh()->status);
        Event::assertDispatchedTimes(BookingConfirmed::class, 1);
        Event::assertNotDispatched(PaymentRefundDue::class);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_every_webhook_is_kept_in_raw_payload(): void
    {
        $payment = $this->makePayment($this->makeBooking());

        $this->webhook($this->succeeded());
        $this->webhook($this->succeeded());

        $raw = $payment->fresh()->raw_payload;
        $this->assertCount(2, $raw);
        $this->assertSame('webhook', $raw[0]['source']);
        $this->assertSame('fake_ref_1', $raw[0]['payload']['provider_ref']);
        $this->assertNotEmpty($raw[0]['received_at']);
    }

    public function test_invalid_signature_gets_400_and_changes_nothing(): void
    {
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);

        $this->webhook($this->succeeded(), 'signature-falsifiee')->assertStatus(400);
        $this->webhook($this->succeeded(), '')->assertStatus(400);

        $this->assertSame('pending_payment', $booking->fresh()->status);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->raw_payload);
    }

    public function test_signature_of_a_different_body_is_refused(): void
    {
        $booking = $this->makeBooking();
        $this->makePayment($booking);
        $signatureOfAnotherBody = FakePaymentProvider::sign(json_encode($this->succeeded('autre_ref')), 'test-secret');

        $this->webhook($this->succeeded(), $signatureOfAnotherBody)->assertStatus(400);

        $this->assertSame('pending_payment', $booking->fresh()->status);
    }

    public function test_webhook_is_refused_when_no_secret_is_configured(): void
    {
        config(['payments.fake.webhook_secret' => null]);
        $booking = $this->makeBooking();
        $this->makePayment($booking);

        // Même une signature calculée avec un secret vide ne doit pas passer.
        $this->webhook($this->succeeded(), FakePaymentProvider::sign(json_encode($this->succeeded()), ''))->assertStatus(400);

        $this->assertSame('pending_payment', $booking->fresh()->status);
    }

    public function test_unknown_provider_gets_404(): void
    {
        $this->webhook($this->succeeded(), null, 'inconnu')->assertNotFound();
    }

    public function test_unknown_reference_answers_200_without_side_effects(): void
    {
        $booking = $this->makeBooking();
        $this->makePayment($booking);

        $this->webhook($this->succeeded('reference_inconnue'))->assertOk();

        $this->assertSame('pending_payment', $booking->fresh()->status);
    }

    public function test_ip_allowlist_is_enforced_when_configured(): void
    {
        config(['payments.webhook_allowed_ips.fake' => ['203.0.113.10']]);
        $booking = $this->makeBooking();
        $this->makePayment($booking);

        $this->webhook($this->succeeded())->assertForbidden(); // 127.0.0.1 n'est pas dans la liste
        $this->assertSame('pending_payment', $booking->fresh()->status);

        config(['payments.webhook_allowed_ips.fake' => ['127.0.0.1']]);
        $this->webhook($this->succeeded())->assertOk();
        $this->assertSame('confirmed', $booking->fresh()->status);
    }

    public function test_failed_payment_leaves_the_booking_pending_until_expiry(): void
    {
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);

        $this->webhook(['provider_ref' => 'fake_ref_1', 'status' => 'failed'])->assertOk();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('pending_payment', $booking->fresh()->status);
    }

    public function test_a_failed_event_never_downgrades_a_succeeded_payment(): void
    {
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);

        $this->webhook($this->succeeded());
        $this->webhook(['provider_ref' => 'fake_ref_1', 'status' => 'failed']);

        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame('confirmed', $booking->fresh()->status);
    }

    public function test_amount_mismatch_is_never_accepted(): void
    {
        Event::fake([BookingConfirmed::class, PaymentRefundDue::class]);
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);

        $this->webhook($this->succeeded('fake_ref_1', 500))->assertOk(); // 500 payés au lieu de 3000

        $this->assertSame('pending_payment', $booking->fresh()->status);
        $this->assertSame('refund_due', $payment->fresh()->status);
        Event::assertNotDispatched(BookingConfirmed::class);
        Event::assertDispatched(PaymentRefundDue::class);
    }

    public function test_late_payment_confirms_an_expired_booking_when_the_slot_is_still_free(): void
    {
        Event::fake([BookingConfirmed::class]);
        $booking = $this->makeBooking('2026-12-02 10:00:00', Booking::EXPIRED);
        $payment = $this->makePayment($booking);

        $this->webhook($this->succeeded())->assertOk();

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('succeeded', $payment->fresh()->status);
        Event::assertDispatched(BookingConfirmed::class);
    }

    public function test_late_payment_is_marked_refund_due_when_the_slot_was_taken(): void
    {
        Event::fake([BookingConfirmed::class, PaymentRefundDue::class]);
        $expired = $this->makeBooking('2026-12-02 10:00:00', Booking::EXPIRED);
        $payment = $this->makePayment($expired);
        $this->makeBooking('2026-12-02 10:30:00', Booking::CONFIRMED); // un autre client a repris le créneau

        $this->webhook($this->succeeded())->assertOk();

        $this->assertSame('expired', $expired->fresh()->status);
        $this->assertSame('refund_due', $payment->fresh()->status);
        Event::assertNotDispatched(BookingConfirmed::class);
        Event::assertDispatched(PaymentRefundDue::class);
    }

    public function test_late_payment_after_the_appointment_time_is_refund_due(): void
    {
        $expired = $this->makeBooking('2026-11-30 10:00:00', Booking::EXPIRED);
        $payment = $this->makePayment($expired);

        $this->webhook($this->succeeded())->assertOk();

        $this->assertSame('refund_due', $payment->fresh()->status);
        $this->assertSame('expired', $expired->fresh()->status);
    }

    public function test_payment_for_a_cancelled_booking_is_refund_due(): void
    {
        $booking = $this->makeBooking('2026-12-02 10:00:00', Booking::CANCELLED_BY_PRO);
        $payment = $this->makePayment($booking);

        $this->webhook($this->succeeded())->assertOk();

        $this->assertSame('cancelled_by_pro', $booking->fresh()->status);
        $this->assertSame('refund_due', $payment->fresh()->status);
    }

    public function test_a_second_payment_for_an_already_confirmed_booking_is_refund_due(): void
    {
        $booking = $this->makeBooking();
        $first = $this->makePayment($booking, Payment::PENDING, 'fake_ref_1');
        $second = $this->makePayment($booking, Payment::PENDING, 'fake_ref_2');

        $this->webhook($this->succeeded('fake_ref_1'))->assertOk();
        $this->webhook($this->succeeded('fake_ref_2'))->assertOk();

        $this->assertSame('succeeded', $first->fresh()->status);
        $this->assertSame('refund_due', $second->fresh()->status);
        $this->assertSame('confirmed', $booking->fresh()->status);
    }

    public function test_a_payment_that_arrives_before_the_expiry_job_still_confirms(): void
    {
        // La retenue est échue (08:10 < 08:30) mais la tâche d'expiration n'a pas encore tourné.
        $booking = $this->makeBooking('2026-12-02 10:00:00', Booking::PENDING_PAYMENT, '2026-12-01 08:10:00');
        $this->makePayment($booking);
        $this->travelTo('2026-12-01 08:30:00');

        $this->webhook($this->succeeded())->assertOk();

        $this->assertSame('confirmed', $booking->fresh()->status);
    }
}
