<?php

namespace Tests\Feature;

use App\Events\BookingExpired;
use App\Models\Booking;
use App\Models\Payment;
use App\Payments\FakePaymentProvider;
use App\Payments\PaymentReconciler;
use App\Payments\PaymentStatus;
use App\Services\Booking\BookingExpirer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreatesBookings;
use Tests\TestCase;

/** Règles métier n°2 (expiration) et n°4 (réconciliation des webhooks perdus). */
class PaymentReconciliationTest extends TestCase
{
    use CreatesBookings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookings();
    }

    private function reconcile(): array
    {
        return app(PaymentReconciler::class)->reconcile();
    }

    private function paid(string $ref = 'fake_ref_1'): void
    {
        app(FakePaymentProvider::class)->remember($ref, PaymentStatus::Succeeded, 3000);
    }

    public function test_a_lost_webhook_is_recovered_by_the_reconciliation(): void
    {
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);
        $this->travel(5)->minutes(); // laisse sa chance au webhook, puis interroge le fournisseur
        $this->paid();

        $stats = $this->reconcile();

        $this->assertSame(1, $stats['updated']);
        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame('reconciliation', $payment->fresh()->raw_payload[0]['source']);
    }

    public function test_a_payment_whose_webhook_is_lost_is_reconciled_in_under_10_minutes(): void
    {
        // Critère d'acceptation : webhook perdu -> réconcilié en moins de 10 minutes (tâche toutes les 5 minutes).
        $booking = $this->makeBooking();
        $this->makePayment($booking);
        $this->paid();

        $this->travel(5)->minutes(); // première exécution de la tâche planifiée

        $this->reconcile();
        $this->assertSame('confirmed', $booking->fresh()->status);
    }

    public function test_the_reconciliation_runs_every_five_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'payments:reconcile'));

        $this->assertNotNull($event, 'payments:reconcile doit être planifiée');
        $this->assertSame('*/5 * * * *', $event->expression);
    }

    public function test_a_recent_payment_is_left_to_the_webhook(): void
    {
        $this->makePayment($this->makeBooking());
        $this->paid();

        $stats = $this->reconcile(); // créé à l'instant : pas encore interrogé

        $this->assertSame(0, $stats['checked']);
    }

    public function test_a_still_pending_payment_is_left_untouched(): void
    {
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);
        $this->travel(5)->minutes();

        $stats = $this->reconcile();

        $this->assertSame(1, $stats['checked']);
        $this->assertSame(0, $stats['updated']);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending_payment', $booking->fresh()->status);
    }

    public function test_a_failed_payment_is_recorded(): void
    {
        $payment = $this->makePayment($this->makeBooking());
        app(FakePaymentProvider::class)->remember('fake_ref_1', PaymentStatus::Failed);
        $this->travel(5)->minutes();

        $this->reconcile();

        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_reconciling_twice_confirms_only_once(): void
    {
        $payment = $this->makePayment($this->makeBooking());
        $this->paid();
        $this->travel(5)->minutes();

        $this->reconcile();
        $second = $this->reconcile(); // le paiement n'est plus « pending » : plus rien à interroger

        $this->assertSame(0, $second['checked']);
        $this->assertCount(1, $payment->fresh()->raw_payload);
    }

    public function test_late_reconciled_payment_follows_the_late_payment_rules(): void
    {
        $expired = $this->makeBooking('2026-12-02 10:00:00', Booking::EXPIRED);
        $payment = $this->makePayment($expired);
        $this->paid();
        $this->travel(5)->minutes();

        $this->reconcile();

        $this->assertSame('confirmed', $expired->fresh()->status);
        $this->assertSame('succeeded', $payment->fresh()->status);
    }

    public function test_a_payment_pending_for_a_day_is_abandoned(): void
    {
        $payment = $this->makePayment($this->makeBooking());
        $this->travel(25)->hours();

        $stats = $this->reconcile();

        $this->assertSame(1, $stats['abandoned']);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertStringContainsString('abandonné', $payment->fresh()->raw_payload[0]['payload']['reason']);
    }

    public function test_a_payment_without_provider_reference_is_abandoned_after_15_minutes(): void
    {
        $payment = $this->makePayment($this->makeBooking(), Payment::PENDING, null);
        $this->travel(10)->minutes();
        $this->assertSame(0, $this->reconcile()['abandoned']);

        $this->travel(10)->minutes();
        $this->assertSame(1, $this->reconcile()['abandoned']);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_an_unreachable_provider_does_not_break_the_run(): void
    {
        $payment = $this->makePayment($this->makeBooking());
        $payment->update(['provider' => 'inconnu']);
        $this->travel(5)->minutes();

        $stats = $this->reconcile();

        $this->assertSame(0, $stats['updated']);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    // --- Expiration des créneaux (règle n°2) ---

    public function test_unpaid_hold_is_released_after_ten_minutes(): void
    {
        Event::fake([BookingExpired::class]);
        $booking = $this->makeBooking('2026-12-02 10:00:00', Booking::PENDING_PAYMENT, '2026-12-01 08:10:00');

        $this->travelTo('2026-12-01 08:09:00');
        $this->assertSame(0, app(BookingExpirer::class)->expireDue());
        $this->assertSame('pending_payment', $booking->fresh()->status);

        $this->travelTo('2026-12-01 08:10:30');
        $this->assertSame(1, app(BookingExpirer::class)->expireDue());
        $this->assertSame('expired', $booking->fresh()->status);
        Event::assertDispatchedTimes(BookingExpired::class, 1);
    }

    public function test_confirmed_and_future_bookings_are_not_expired(): void
    {
        $confirmed = $this->makeBooking('2026-12-02 10:00:00', Booking::CONFIRMED);
        $held = $this->makeBooking('2026-12-02 12:00:00', Booking::PENDING_PAYMENT, '2026-12-01 09:00:00');
        $this->travelTo('2026-12-01 08:30:00');

        $this->assertSame(0, app(BookingExpirer::class)->expireDue());
        $this->assertSame('confirmed', $confirmed->fresh()->status);
        $this->assertSame('pending_payment', $held->fresh()->status);
    }

    public function test_expiring_twice_notifies_only_once(): void
    {
        Event::fake([BookingExpired::class]);
        $this->makeBooking('2026-12-02 10:00:00', Booking::PENDING_PAYMENT, '2026-12-01 08:10:00');
        $this->travelTo('2026-12-01 08:20:00');

        app(BookingExpirer::class)->expireDue();
        app(BookingExpirer::class)->expireDue();

        Event::assertDispatchedTimes(BookingExpired::class, 1);
    }

    public function test_expire_command_and_schedule(): void
    {
        $booking = $this->makeBooking('2026-12-02 10:00:00', Booking::PENDING_PAYMENT, '2026-12-01 08:10:00');
        $this->travelTo('2026-12-01 08:20:00');

        $this->artisan('bookings:expire')->expectsOutput('1 rendez-vous expiré(s).')->assertSuccessful();
        $this->assertSame('expired', $booking->fresh()->status);

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'bookings:expire'));
        $this->assertSame('* * * * *', $event->expression);
    }
}
