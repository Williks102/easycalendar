<?php

namespace Tests\Feature;

use App\Events\BookingConfirmed;
use App\Models\Booking;
use App\Models\Payment;
use App\Payments\PaymentEvent;
use App\Payments\PaymentProcessor;
use App\Payments\PaymentStatus;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreatesBookings;
use Tests\Concerns\RunsInParallel;
use Tests\TestCase;

/** Un même webhook reçu plusieurs fois en même temps ne confirme qu'une fois (règle métier n°3). */
class ConcurrentPaymentTest extends TestCase
{
    use CreatesBookings;
    use DatabaseTruncation;
    use RunsInParallel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessForkIsAvailable();
        $this->setUpBookings();
    }

    protected function tearDown(): void
    {
        DB::statement('TRUNCATE professionals, services, availability_rules, availability_exceptions, customers, bookings, payments, reminders RESTART IDENTITY CASCADE');

        parent::tearDown();
    }

    public function test_the_same_payment_applied_by_several_processes_confirms_exactly_once(): void
    {
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);

        // Chaque processus compte lui-même les confirmations qu'il a déclenchées.
        $results = $this->runInParallel(6, function (int $i) use ($payment) {
            $confirmed = 0;
            Event::listen(BookingConfirmed::class, function () use (&$confirmed) {
                $confirmed++;
            });
            app(PaymentProcessor::class)->apply($payment->id, new PaymentEvent('fake_ref_1', PaymentStatus::Succeeded, 3000, ['worker' => $i]), 'webhook');

            return "confirmed:$confirmed";
        });

        $this->assertSame(1, collect($results)->filter(fn ($r) => $r === 'confirmed:1')->count(), 'Un seul processus confirme : '.json_encode($results));
        $this->assertSame(5, collect($results)->filter(fn ($r) => $r === 'confirmed:0')->count(), json_encode($results));
        $this->assertSame('confirmed', Booking::firstOrFail()->status);
        $this->assertSame('succeeded', Payment::firstOrFail()->status);
        $this->assertCount(6, Payment::firstOrFail()->raw_payload, 'Chaque événement reste tracé');
    }

    public function test_a_webhook_and_the_reconciliation_racing_confirm_exactly_once(): void
    {
        $booking = $this->makeBooking();
        $payment = $this->makePayment($booking);

        $results = $this->runInParallel(4, function (int $i) use ($payment) {
            $confirmed = 0;
            Event::listen(BookingConfirmed::class, function () use (&$confirmed) {
                $confirmed++;
            });
            app(PaymentProcessor::class)->apply($payment->id, new PaymentEvent('fake_ref_1', PaymentStatus::Succeeded, 3000), $i % 2 === 0 ? 'webhook' : 'reconciliation');

            return "confirmed:$confirmed";
        });

        $this->assertSame(1, collect($results)->filter(fn ($r) => $r === 'confirmed:1')->count(), json_encode($results));
        $this->assertSame('succeeded', Payment::firstOrFail()->status);
    }
}
