<?php

namespace Tests\Feature;

use App\Events\BookingConfirmed;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Reminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBookings;
use Tests\Support\RecordingWhatsApp;
use Tests\TestCase;

/** Annulation et report par le lien du message, sans compte. Référence : mardi 2026-12-01 08:00 UTC. */
class CustomerLinkTest extends TestCase
{
    use CreatesBookings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookings();
        $this->useRecordingMessaging();
    }

    private function paid(string $startsAt = '2026-12-03 10:00:00'): array
    {
        $booking = $this->makeBooking($startsAt, Booking::CONFIRMED);
        $payment = $this->makePayment($booking, Payment::SUCCEEDED, 'fake_ref_'.$booking->id);
        event(new BookingConfirmed($booking));

        return [$booking, $payment];
    }

    public function test_the_link_shows_what_the_client_can_do_and_what_happens_to_the_deposit(): void
    {
        [$early] = $this->paid('2026-12-03 10:00:00');      // dans 26 h
        [$late] = $this->paid('2026-12-02 06:00:00');       // dans 22 h
        $unpaid = $this->makeBooking('2026-12-04 10:00:00');
        $this->makePayment($unpaid, Payment::PENDING, 'fake_ref_x');

        $this->getJson("/api/v1/public/bookings/{$early->cancel_token}")->assertOk()
            ->assertJsonPath('can_cancel', true)->assertJsonPath('can_reschedule', true)
            ->assertJsonPath('cancellation_deposit', 'refund')->assertJsonPath('free_cancellation_hours', 24);
        $this->getJson("/api/v1/public/bookings/{$late->cancel_token}")
            ->assertJsonPath('can_cancel', true)->assertJsonPath('can_reschedule', false)->assertJsonPath('cancellation_deposit', 'kept');
        $this->getJson("/api/v1/public/bookings/{$unpaid->cancel_token}")
            ->assertJsonPath('can_cancel', true)->assertJsonPath('can_reschedule', false)->assertJsonPath('cancellation_deposit', 'none');
    }

    public function test_a_finished_or_cancelled_booking_cannot_be_acted_on(): void
    {
        foreach ([Booking::CANCELLED_BY_CUSTOMER, Booking::CANCELLED_BY_PRO, Booking::COMPLETED, Booking::NO_SHOW, Booking::EXPIRED] as $i => $status) {
            $booking = $this->makeBooking('2026-12-0'.($i + 3).' 10:00:00', $status);
            $this->getJson("/api/v1/public/bookings/{$booking->cancel_token}")->assertJsonPath('can_cancel', false)->assertJsonPath('can_reschedule', false);
            $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")->assertStatus(409);
        }
    }

    public function test_cancelling_early_refunds_the_deposit_and_frees_the_slot(): void
    {
        [$booking, $payment] = $this->paid('2026-12-03 10:00:00');

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")
            ->assertOk()->assertJsonPath('status', 'cancelled_by_customer')->assertJsonPath('deposit', 'refund_due');

        $this->assertSame('refund_due', $payment->fresh()->status);
        $this->getJson("/api/v1/public/salon-ama/slots?service_id={$this->service->id}&date=2026-12-03")->assertJsonFragment(['2026-12-03T10:00:00Z']);
    }

    public function test_cancelling_late_keeps_the_deposit_with_the_professional(): void
    {
        [$booking, $payment] = $this->paid('2026-12-02 06:00:00');

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")
            ->assertOk()->assertJsonPath('deposit', 'deposit_kept');

        $this->assertSame('succeeded', $payment->fresh()->status);
    }

    public function test_cancelling_twice_is_refused_the_second_time(): void
    {
        [$booking] = $this->paid();

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")->assertOk();
        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")->assertStatus(409);
    }

    public function test_an_appointment_that_already_started_cannot_be_cancelled_by_the_client(): void
    {
        [$booking] = $this->paid('2026-11-30 10:00:00');

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")->assertStatus(409);
        $this->assertSame('confirmed', $booking->fresh()->status);
    }

    public function test_a_pending_booking_can_be_given_up_without_any_deposit(): void
    {
        $booking = $this->makeBooking('2026-12-04 10:00:00');
        $payment = $this->makePayment($booking);

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")->assertOk()->assertJsonPath('deposit', 'no_deposit');

        $this->assertSame('cancelled_by_customer', $booking->fresh()->status);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_an_unknown_or_malformed_token_is_404_everywhere(): void
    {
        foreach (['abc', str_repeat('f', 64)] as $token) {
            $this->getJson("/api/v1/public/bookings/$token")->assertNotFound();
            $this->postJson("/api/v1/public/bookings/$token/cancel")->assertNotFound();
            $this->getJson("/api/v1/public/bookings/$token/slots?date=2026-12-05")->assertNotFound();
            $this->postJson("/api/v1/public/bookings/$token/reschedule", ['starts_at' => '2026-12-05T10:00:00Z'])->assertNotFound();
        }
    }

    public function test_cancelling_tells_the_professional_by_message(): void
    {
        [$booking] = $this->paid();

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")->assertOk();

        $texts = array_column(RecordingWhatsApp::toNumber('+2250700000001'), 'text');
        $this->assertContains("Le rendez-vous du jeudi 3 décembre 2026 à 10:00 chez Salon Ama a été annulé. L'acompte est remboursé au client.", $texts);
    }

    // --- Report ---

    public function test_the_free_slots_for_rescheduling_exclude_other_bookings_but_not_the_one_being_moved(): void
    {
        [$booking] = $this->paid('2026-12-03 10:00:00');
        $this->makeBooking('2026-12-03 14:00:00', Booking::CONFIRMED);

        $slots = $this->getJson("/api/v1/public/bookings/{$booking->cancel_token}/slots?date=2026-12-03")->assertOk()->json('slots');

        $this->assertContains('2026-12-03T10:00:00Z', $slots, 'Son propre créneau reste proposé');
        $this->assertContains('2026-12-03T10:30:00Z', $slots, 'Un créneau qui chevauche son ancien horaire est libre');
        $this->assertNotContains('2026-12-03T14:00:00Z', $slots);
        $this->assertNotContains('2026-12-03T13:30:00Z', $slots);
    }

    public function test_rescheduling_moves_the_booking_and_carries_the_deposit_over(): void
    {
        [$booking, $payment] = $this->paid('2026-12-03 10:00:00');
        $token = $booking->cancel_token;

        $this->postJson("/api/v1/public/bookings/$token/reschedule", ['starts_at' => '2026-12-04T15:00:00Z'])
            ->assertOk()->assertJsonPath('status', 'confirmed')->assertJsonPath('starts_at', '2026-12-04T15:00:00Z')->assertJsonPath('ends_at', '2026-12-04T16:00:00Z');

        $booking->refresh();
        $this->assertSame('2026-12-04 15:00:00', $booking->starts_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-04 16:00:00', $booking->blocked_until->utc()->format('Y-m-d H:i:s'));
        $this->assertSame($token, $booking->cancel_token, 'Le même lien reste valable');
        $this->assertSame('succeeded', $payment->fresh()->status, "L'acompte est reporté, pas remboursé");
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_rescheduling_to_a_slot_that_overlaps_its_old_time_is_allowed(): void
    {
        [$booking] = $this->paid('2026-12-03 10:00:00');

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/reschedule", ['starts_at' => '2026-12-03T10:30:00Z'])->assertOk();
    }

    public function test_rescheduling_frees_the_old_slot_and_takes_the_new_one(): void
    {
        [$booking] = $this->paid('2026-12-03 10:00:00');

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/reschedule", ['starts_at' => '2026-12-04T15:00:00Z'])->assertOk();

        $old = $this->getJson("/api/v1/public/salon-ama/slots?service_id={$this->service->id}&date=2026-12-03")->json('slots');
        $new = $this->getJson("/api/v1/public/salon-ama/slots?service_id={$this->service->id}&date=2026-12-04")->json('slots');
        $this->assertContains('2026-12-03T10:00:00Z', $old);
        $this->assertNotContains('2026-12-04T15:00:00Z', $new);
    }

    public function test_rescheduling_less_than_24h_before_is_refused(): void
    {
        [$booking] = $this->paid('2026-12-02 06:00:00'); // dans 22 h

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/reschedule", ['starts_at' => '2026-12-04T15:00:00Z'])
            ->assertStatus(409)->assertJsonPath('message', "Le report n'est possible que plus de 24 h avant le rendez-vous.");

        $this->assertSame('2026-12-02 06:00:00', $booking->fresh()->starts_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_rescheduling_onto_a_taken_slot_gets_409(): void
    {
        [$booking] = $this->paid('2026-12-03 10:00:00');
        $this->makeBooking('2026-12-04 15:00:00', Booking::CONFIRMED);

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/reschedule", ['starts_at' => '2026-12-04T15:00:00Z'])->assertStatus(409);
        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/reschedule", ['starts_at' => '2026-12-04T14:30:00Z'])->assertStatus(409); // chevauche

        $this->assertSame('2026-12-03 10:00:00', $booking->fresh()->starts_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_rescheduling_outside_the_schedule_or_with_bad_input_is_422(): void
    {
        [$booking] = $this->paid('2026-12-03 10:00:00');
        $url = "/api/v1/public/bookings/{$booking->cancel_token}/reschedule";

        $this->postJson($url, ['starts_at' => '2026-12-04T03:00:00Z'])->assertStatus(422)->assertJsonValidationErrors('starts_at'); // fermé
        $this->postJson($url, ['starts_at' => '2026-12-04T15:10:00Z'])->assertStatus(422); // hors du pas
        $this->postJson($url, ['starts_at' => '2026-11-30T15:00:00Z'])->assertStatus(422); // passé
        $this->postJson($url, ['starts_at' => 'demain'])->assertStatus(422);
        $this->postJson($url, [])->assertStatus(422);
    }

    public function test_only_a_confirmed_booking_can_be_rescheduled(): void
    {
        $pending = $this->makeBooking('2026-12-04 10:00:00');
        $this->makePayment($pending);
        $cancelled = $this->makeBooking('2026-12-05 10:00:00', Booking::CANCELLED_BY_PRO);

        foreach ([$pending, $cancelled] as $booking) {
            $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/reschedule", ['starts_at' => '2026-12-06T10:00:00Z'])->assertStatus(409);
        }
    }

    public function test_rescheduling_recreates_the_reminders_and_resends_the_confirmation(): void
    {
        [$booking] = $this->paid('2026-12-03 10:00:00');
        $oldD1 = Reminder::where('booking_id', $booking->id)->where('kind', 'reminder_d1')->firstOrFail();
        RecordingWhatsApp::$sent = [];

        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/reschedule", ['starts_at' => '2026-12-05T15:00:00Z'])->assertOk();

        $this->assertSame('cancelled', $oldD1->fresh()->status, 'Le rappel de l\'ancien créneau est annulé');
        $newD1 = Reminder::where('booking_id', $booking->id)->where('kind', 'reminder_d1')->where('status', 'scheduled')->firstOrFail();
        $this->assertSame('2026-12-04 15:00:00', $newD1->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $newH2 = Reminder::where('booking_id', $booking->id)->where('kind', 'reminder_h2')->where('status', 'scheduled')->firstOrFail();
        $this->assertSame('2026-12-05 13:00:00', $newH2->scheduled_at->utc()->format('Y-m-d H:i:s'));

        $client = array_column(RecordingWhatsApp::toNumber('+2250700000000'), 'text');
        $this->assertCount(1, $client);
        $this->assertStringContainsString('le samedi 5 décembre 2026 à 15:00', $client[0]);
        $this->assertCount(1, RecordingWhatsApp::toNumber('+2250700000001'), 'Le professionnel est prévenu du nouvel horaire');

        // L'ancien rappel ne part pas, le nouveau oui.
        $this->travelTo('2026-12-02 10:05:00');
        $this->artisan('reminders:send');
        $this->assertSame(0, count(array_filter(RecordingWhatsApp::$sent, fn ($m) => $m['template'] === 'reminder_d1')));
        $this->travelTo('2026-12-04 15:05:00');
        $this->artisan('reminders:send');
        $this->assertSame(1, count(array_filter(RecordingWhatsApp::$sent, fn ($m) => $m['template'] === 'reminder_d1')));
    }

    public function test_cancel_and_reschedule_requests_are_rate_limited(): void
    {
        $booking = $this->makeBooking('2026-12-04 10:00:00', Booking::EXPIRED);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")->assertStatus(409);
        }
        $this->postJson("/api/v1/public/bookings/{$booking->cancel_token}/cancel")->assertStatus(429);
    }

    public function test_slots_for_rescheduling_validate_the_date(): void
    {
        [$booking] = $this->paid();

        $this->getJson("/api/v1/public/bookings/{$booking->cancel_token}/slots")->assertStatus(422);
        $this->getJson("/api/v1/public/bookings/{$booking->cancel_token}/slots?date=2026-11-01")->assertStatus(422);
        $this->getJson("/api/v1/public/bookings/{$booking->cancel_token}/slots?date=2027-06-01")->assertStatus(422);
    }
}
