<?php

namespace Tests\Feature;

use App\Events\BookingCancelled;
use App\Events\PaymentRefundDue;
use App\Models\Booking;
use App\Models\Payment;
use App\Payments\PaymentEvent;
use App\Payments\PaymentProcessor;
use App\Payments\PaymentStatus;
use App\Services\Booking\BookingCancellation;
use App\Services\Booking\BookingNotCancellable;
use App\Services\Booking\SlotCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreatesBookings;
use Tests\TestCase;

/** Sort de l'acompte à l'annulation (docs/SPEC.md, section 4). Référence : mardi 2026-12-01 08:00 UTC. */
class BookingCancellationTest extends TestCase
{
    use CreatesBookings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookings();
    }

    private function paidBooking(string $startsAt): array
    {
        $booking = $this->makeBooking($startsAt, Booking::CONFIRMED);

        return [$booking, $this->makePayment($booking, Payment::SUCCEEDED)];
    }

    public function test_client_cancelling_more_than_24h_before_is_refunded(): void
    {
        Event::fake([BookingCancelled::class, PaymentRefundDue::class]);
        [$booking, $payment] = $this->paidBooking('2026-12-03 10:00:00'); // dans 26 h

        $outcome = app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_CUSTOMER);

        $this->assertSame(BookingCancellation::REFUND_DUE, $outcome);
        $this->assertSame('cancelled_by_customer', $booking->fresh()->status);
        $this->assertSame('refund_due', $payment->fresh()->status);
        Event::assertDispatched(BookingCancelled::class, fn ($e) => $e->by === 'customer');
        Event::assertDispatched(PaymentRefundDue::class);
    }

    public function test_client_cancelling_less_than_24h_before_keeps_the_deposit_with_the_pro(): void
    {
        Event::fake([PaymentRefundDue::class]);
        [$booking, $payment] = $this->paidBooking('2026-12-02 06:00:00'); // dans 22 h

        $outcome = app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_CUSTOMER);

        $this->assertSame(BookingCancellation::DEPOSIT_KEPT, $outcome);
        $this->assertSame('cancelled_by_customer', $booking->fresh()->status);
        $this->assertSame('succeeded', $payment->fresh()->status);
        Event::assertNotDispatched(PaymentRefundDue::class);
    }

    public function test_the_24h_limit_is_inclusive_at_exactly_24h(): void
    {
        [$booking] = $this->paidBooking('2026-12-02 08:00:00'); // exactement 24 h

        $this->assertTrue(app(BookingCancellation::class)->isFreeCancellation($booking));
        $this->assertFalse(app(BookingCancellation::class)->isFreeCancellation($booking, CarbonImmutable::parse('2026-12-01 08:00:01')));
    }

    public function test_professional_cancelling_always_refunds_even_at_the_last_minute(): void
    {
        [$booking, $payment] = $this->paidBooking('2026-12-01 09:00:00'); // dans 1 h

        $outcome = app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_PRO);

        $this->assertSame(BookingCancellation::REFUND_DUE, $outcome);
        $this->assertSame('cancelled_by_pro', $booking->fresh()->status);
        $this->assertSame('refund_due', $payment->fresh()->status);
    }

    public function test_cancelling_an_unpaid_booking_has_no_deposit_to_settle(): void
    {
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);

        $outcome = app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_PRO);

        $this->assertSame(BookingCancellation::NO_DEPOSIT, $outcome);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_late_payment_after_cancellation_ends_up_refund_due(): void
    {
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);
        app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_PRO);

        app(PaymentProcessor::class)->apply($payment->id, new PaymentEvent('fake_ref_1', PaymentStatus::Succeeded, 3000), 'webhook');

        $this->assertSame('refund_due', $payment->fresh()->status);
        $this->assertSame('cancelled_by_pro', $booking->fresh()->status);
    }

    public function test_the_slot_is_free_again_after_cancellation(): void
    {
        [$booking] = $this->paidBooking('2026-12-03 10:00:00');
        app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_CUSTOMER);

        $slots = app(SlotCalculator::class)->freeSlots($this->pro, $this->service, '2026-12-03');

        $this->assertContains('10:00', array_map(fn ($s) => $s->format('H:i'), $slots));
    }

    public function test_only_active_bookings_can_be_cancelled(): void
    {
        foreach ([Booking::EXPIRED, Booking::COMPLETED, Booking::NO_SHOW, Booking::CANCELLED_BY_PRO, Booking::CANCELLED_BY_CUSTOMER] as $status) {
            $booking = $this->makeBooking('2026-12-05 10:00:00', $status);
            try {
                app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_PRO);
                $this->fail("« $status » ne doit pas être annulable");
            } catch (BookingNotCancellable) {
                $this->assertSame($status, $booking->fresh()->status);
            }
        }
    }

    public function test_a_client_cannot_cancel_an_appointment_that_already_started(): void
    {
        [$booking, $payment] = $this->paidBooking('2026-11-30 10:00:00');

        $this->expectException(BookingNotCancellable::class);
        try {
            app(BookingCancellation::class)->cancel($booking, BookingCancelled::BY_CUSTOMER);
        } finally {
            $this->assertSame('confirmed', $booking->fresh()->status);
            $this->assertSame('succeeded', $payment->fresh()->status);
        }
    }

    public function test_cancelling_twice_refunds_only_once(): void
    {
        Event::fake([PaymentRefundDue::class]);
        [$booking] = $this->paidBooking('2026-12-03 10:00:00');
        $service = app(BookingCancellation::class);

        $service->cancel($booking, BookingCancelled::BY_PRO);
        try {
            $service->cancel($booking, BookingCancelled::BY_PRO);
        } catch (BookingNotCancellable) {
        }

        Event::assertDispatchedTimes(PaymentRefundDue::class, 1);
    }

    public function test_pro_cancellation_through_the_api_marks_the_deposit_refund_due(): void
    {
        [$booking, $payment] = $this->paidBooking('2026-12-03 10:00:00');

        $this->actingAs($this->pro, 'sanctum')->patchJson("/api/v1/bookings/{$booking->id}", ['status' => 'cancelled_by_pro'])
            ->assertOk()->assertJsonPath('status', 'cancelled_by_pro');

        $this->assertSame('refund_due', $payment->fresh()->status);
    }

    public function test_pro_cancellation_of_an_unpayable_status_is_a_422(): void
    {
        $booking = $this->makeBooking('2026-12-03 10:00:00', Booking::EXPIRED);

        $this->actingAs($this->pro, 'sanctum')->patchJson("/api/v1/bookings/{$booking->id}", ['status' => 'cancelled_by_pro'])
            ->assertStatus(422)->assertJsonValidationErrors('status');
    }
}
