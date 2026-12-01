<?php

namespace Tests\Feature;

use App\Events\BookingCancelled;
use App\Events\BookingConfirmed;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Reminder;
use App\Payments\PaymentEvent;
use App\Payments\PaymentProcessor;
use App\Payments\PaymentStatus;
use App\Services\Booking\BookingCancellation;
use App\Services\Booking\BookingExpirer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBookings;
use Tests\Support\RecordingWhatsApp;
use Tests\TestCase;

/** Messages d'annulation, d'expiration du paiement et de paiement tardif. Référence : mardi 2026-12-01 08:00 UTC. */
class NotificationFlowsTest extends TestCase
{
    use CreatesBookings;
    use RefreshDatabase;

    private const CLIENT = '+2250700000000';

    private const PRO = '+2250700000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookings();
        $this->useRecordingMessaging();
    }

    private function paid(string $startsAt = '2026-12-03 10:00:00'): Booking
    {
        $booking = $this->makeBooking($startsAt, Booking::CONFIRMED);
        $this->makePayment($booking, Payment::SUCCEEDED);
        event(new BookingConfirmed($booking));

        return $booking;
    }

    private function texts(string $to, string $template): array
    {
        return array_values(array_map(fn ($m) => $m['text'], array_filter(RecordingWhatsApp::toNumber($to), fn ($m) => $m['template'] === $template)));
    }

    public function test_pro_cancelling_tells_the_client_and_promises_the_refund(): void
    {
        $booking = $this->paid();

        app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_PRO);

        $this->assertSame(['Le rendez-vous du jeudi 3 décembre 2026 à 10:00 chez Salon Ama a été annulé. Votre acompte vous sera remboursé.'], $this->texts(self::CLIENT, 'booking_cancelled'));
        $this->assertSame([], $this->texts(self::PRO, 'booking_cancelled'), 'Le professionnel qui annule n\'est pas prévenu de sa propre annulation');
    }

    public function test_client_cancelling_early_tells_the_pro_the_deposit_is_refunded(): void
    {
        $booking = $this->paid('2026-12-03 10:00:00'); // dans 26 h

        app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_CUSTOMER);

        $this->assertSame(["Le rendez-vous du jeudi 3 décembre 2026 à 10:00 chez Salon Ama a été annulé. L'acompte est remboursé au client."], $this->texts(self::PRO, 'booking_cancelled'));
        $this->assertSame([], $this->texts(self::CLIENT, 'booking_cancelled'));
    }

    public function test_client_cancelling_late_tells_the_pro_they_keep_the_deposit(): void
    {
        $booking = $this->paid('2026-12-02 06:00:00'); // dans 22 h

        app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_CUSTOMER);

        $this->assertSame(["Le rendez-vous du mercredi 2 décembre 2026 à 06:00 chez Salon Ama a été annulé. Vous conservez l'acompte."], $this->texts(self::PRO, 'booking_cancelled'));
    }

    public function test_cancelling_an_unpaid_booking_mentions_no_deposit(): void
    {
        $booking = $this->makeBooking('2026-12-03 10:00:00');
        $this->makePayment($booking);

        app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_PRO);

        $this->assertSame(['Le rendez-vous du jeudi 3 décembre 2026 à 10:00 chez Salon Ama a été annulé.'], $this->texts(self::CLIENT, 'booking_cancelled'));
    }

    public function test_cancelling_cancels_the_pending_reminders(): void
    {
        $booking = $this->paid();
        $this->assertSame(2, Reminder::where('booking_id', $booking->id)->where('status', 'scheduled')->count());

        app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_PRO);

        $this->assertSame(0, Reminder::where('booking_id', $booking->id)->whereIn('kind', ['reminder_d1', 'reminder_h2'])->where('status', 'scheduled')->count());
        $this->assertSame(2, Reminder::where('booking_id', $booking->id)->where('status', 'cancelled')->count());

        $this->travelTo('2026-12-02 10:05:00');
        $this->artisan('reminders:send');
        $this->assertSame([], $this->texts(self::CLIENT, 'reminder_d1'), 'Aucun rappel pour un rendez-vous annulé');
    }

    public function test_cancellation_through_the_pro_api_notifies_the_client(): void
    {
        $booking = $this->paid();

        $this->actingAs($this->pro, 'sanctum')->patchJson("/api/v1/bookings/{$booking->id}", ['status' => 'cancelled_by_pro'])->assertOk();

        $this->assertCount(1, $this->texts(self::CLIENT, 'booking_cancelled'));
    }

    public function test_expired_payment_sends_the_client_a_link_to_book_again(): void
    {
        $booking = $this->makeBooking('2026-12-03 10:00:00', Booking::PENDING_PAYMENT, '2026-12-01 08:10:00');
        $this->makePayment($booking);
        $this->travelTo('2026-12-01 08:20:00');

        app(BookingExpirer::class)->expireDue();

        $this->assertSame(["Votre créneau chez Salon Ama n'a pas été confirmé faute de paiement. Pour réserver à nouveau : ".config('app.frontend_url').'/salon-ama'], $this->texts(self::CLIENT, 'payment_expired'));
        $this->assertSame([], $this->texts(self::PRO, 'payment_expired'));
    }

    public function test_an_expired_booking_sends_the_message_only_once(): void
    {
        $this->makeBooking('2026-12-03 10:00:00', Booking::PENDING_PAYMENT, '2026-12-01 08:10:00');
        $this->travelTo('2026-12-01 08:20:00');

        app(BookingExpirer::class)->expireDue();
        app(BookingExpirer::class)->expireDue();

        $this->assertCount(1, $this->texts(self::CLIENT, 'payment_expired'));
    }

    public function test_the_expiry_message_is_dropped_if_a_late_payment_saved_the_booking(): void
    {
        RecordingWhatsApp::$failAll = true; // le message d'expiration ne peut pas partir tout de suite
        $booking = $this->makeBooking('2026-12-03 10:00:00', Booking::PENDING_PAYMENT, '2026-12-01 08:10:00');
        $payment = $this->makePayment($booking);
        $this->travelTo('2026-12-01 08:20:00');
        app(BookingExpirer::class)->expireDue();

        RecordingWhatsApp::$failAll = false;
        // Paiement tardif : le rendez-vous est confirmé avant que le message d'expiration soit envoyé.
        Reminder::where('kind', 'payment_expired')->where('status', 'failed')->update(['status' => 'scheduled', 'error' => null]);
        app(PaymentProcessor::class)->apply($payment->id, new PaymentEvent('fake_ref_1', PaymentStatus::Succeeded, 3000), 'webhook');
        $this->artisan('reminders:send');

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame([], $this->texts(self::CLIENT, 'payment_expired'));
        $this->assertCount(1, $this->texts(self::CLIENT, 'booking_confirmation'));
    }

    public function test_a_late_payment_that_confirms_the_booking_sends_the_confirmation(): void
    {
        $booking = $this->makeBooking('2026-12-03 10:00:00', Booking::EXPIRED);
        $payment = $this->makePayment($booking);

        app(PaymentProcessor::class)->apply($payment->id, new PaymentEvent('fake_ref_1', PaymentStatus::Succeeded, 3000), 'webhook');

        $this->assertCount(1, $this->texts(self::CLIENT, 'booking_confirmation'));
        $this->assertCount(1, $this->texts(self::PRO, 'pro_new_booking'));
    }

    public function test_a_refund_due_payment_sends_no_confirmation(): void
    {
        $booking = $this->makeBooking('2026-12-03 10:00:00', Booking::CANCELLED_BY_PRO);
        $payment = $this->makePayment($booking);

        app(PaymentProcessor::class)->apply($payment->id, new PaymentEvent('fake_ref_1', PaymentStatus::Succeeded, 3000), 'webhook');

        $this->assertSame([], RecordingWhatsApp::$sent);
    }

    public function test_the_deposit_free_booking_through_the_api_sends_the_confirmation(): void
    {
        $this->service->update(['deposit_xof' => 0]);

        $this->postJson('/api/v1/public/salon-ama/bookings', [
            'service_id' => $this->service->id, 'starts_at' => '2026-12-03T10:00:00Z',
            'customer' => ['name' => 'Koné Awa', 'phone' => self::CLIENT],
        ])->assertCreated();

        $this->assertCount(1, $this->texts(self::CLIENT, 'booking_confirmation'));
        $this->assertCount(1, $this->texts(self::PRO, 'pro_new_booking'));
        $this->assertStringContainsString('Acompte payé : 0 FCFA', $this->texts(self::PRO, 'pro_new_booking')[0]);
    }

    public function test_the_whole_flow_booking_payment_confirmation_through_the_api(): void
    {
        $token = $this->postJson('/api/v1/public/salon-ama/bookings', [
            'service_id' => $this->service->id, 'starts_at' => '2026-12-03T10:00:00Z',
            'customer' => ['name' => 'Koné Awa', 'phone' => self::CLIENT], 'operator' => 'wave',
        ])->assertCreated()->json('token');
        $this->assertSame([], RecordingWhatsApp::$sent, 'Rien n\'est envoyé avant le paiement');

        $ref = Payment::firstOrFail()->provider_ref;
        $this->postJson("/api/v1/dev/fake-payments/$ref", ['status' => 'succeeded'])->assertOk();

        $confirmation = $this->texts(self::CLIENT, 'booking_confirmation');
        $this->assertCount(1, $confirmation);
        $this->assertStringContainsString("/rdv/$token", $confirmation[0]);
        $this->assertCount(1, $this->texts(self::PRO, 'pro_new_booking'));
    }
}
