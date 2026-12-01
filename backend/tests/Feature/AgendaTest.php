<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Service;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agenda du professionnel : GET /bookings et PATCH /bookings/{id}. Référence : mardi 2026-12-01 08:00 UTC. */
class AgendaTest extends TestCase
{
    use RefreshDatabase;

    private Professional $pro;

    private Service $service;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 08:00:00');

        $this->pro = Professional::create(['phone' => '+2250700000001', 'name' => 'Ama', 'slug' => 'salon-ama']);
        $this->service = $this->pro->services()->create(['name' => 'Coupe', 'duration_min' => 60, 'price_xof' => 10000, 'deposit_xof' => 3000]);
        $this->customer = Customer::create(['name' => 'Koné Awa', 'phone_whatsapp' => '+2250700000000']);
    }

    private function book(string $startsAt, string $status = Booking::CONFIRMED, ?Professional $pro = null, int $minutes = 60): Booking
    {
        $start = Carbon::parse($startsAt, 'UTC');
        $pro ??= $this->pro;
        $service = $pro->is($this->pro) ? $this->service : $pro->services()->create(['name' => 'X', 'duration_min' => $minutes, 'price_xof' => 1000, 'deposit_xof' => 0]);

        return Booking::create([
            'professional_id' => $pro->id, 'service_id' => $service->id, 'customer_id' => $this->customer->id,
            'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($minutes), 'blocked_until' => $start->copy()->addMinutes($minutes),
            'status' => $status, 'hold_expires_at' => $status === Booking::PENDING_PAYMENT ? '2026-12-01 08:10:00' : null,
            'cancel_token' => bin2hex(random_bytes(8)),
        ]);
    }

    public function test_list_defaults_to_today_and_the_next_seven_days_in_order(): void
    {
        $this->book('2026-12-03 09:00:00');
        $this->book('2026-12-01 14:00:00');
        $this->book('2026-12-08 12:00:00');  // dernier jour inclus (aujourd'hui + 7)
        $this->book('2026-12-09 09:00:00');  // hors période
        $this->book('2026-11-30 09:00:00');  // hier

        $response = $this->actingAs($this->pro, 'sanctum')->getJson('/api/v1/bookings')->assertOk()->assertJsonCount(3);

        $this->assertSame(['2026-12-01T14:00:00.000000Z', '2026-12-03T09:00:00.000000Z', '2026-12-08T12:00:00.000000Z'], array_column($response->json(), 'starts_at'));
        $response->assertJsonPath('0.customer.name', 'Koné Awa')->assertJsonPath('0.service.name', 'Coupe');
    }

    public function test_list_filters_by_period_and_status_and_hides_the_cancel_token(): void
    {
        $this->book('2026-12-02 09:00:00', Booking::CONFIRMED);
        $this->book('2026-12-02 11:00:00', Booking::CANCELLED_BY_PRO);
        $this->book('2026-12-20 09:00:00', Booking::CONFIRMED);

        $this->actingAs($this->pro, 'sanctum');
        $this->getJson('/api/v1/bookings?from=2026-12-02&to=2026-12-02')->assertOk()->assertJsonCount(2);
        $this->getJson('/api/v1/bookings?from=2026-12-02&to=2026-12-31&status=confirmed')->assertOk()->assertJsonCount(2);
        $response = $this->getJson('/api/v1/bookings?from=2026-12-02&to=2026-12-02&status=cancelled_by_pro')->assertOk()->assertJsonCount(1);
        $this->assertStringNotContainsString('cancel_token', $response->getContent());
    }

    public function test_list_uses_the_professional_timezone_for_day_bounds(): void
    {
        $this->pro->update(['timezone' => 'Africa/Lagos']); // UTC+1 : le 2 décembre local commence le 1er à 23:00 UTC
        $this->book('2026-12-01 23:30:00');
        $this->book('2026-12-02 23:30:00'); // 3 décembre local

        $this->actingAs($this->pro, 'sanctum')->getJson('/api/v1/bookings?from=2026-12-02&to=2026-12-02')->assertOk()->assertJsonCount(1);
    }

    public function test_list_validates_its_filters(): void
    {
        $this->actingAs($this->pro, 'sanctum');
        $this->getJson('/api/v1/bookings?from=demain')->assertStatus(422);
        $this->getJson('/api/v1/bookings?status=paid')->assertStatus(422);
        $this->getJson('/api/v1/bookings?from=2026-12-10&to=2026-12-01')->assertStatus(422);
        $this->getJson('/api/v1/bookings?from=2026-01-01&to=2026-12-31')->assertStatus(422);
    }

    public function test_a_professional_only_sees_their_own_bookings(): void
    {
        $other = Professional::create(['phone' => '+2250700000002', 'name' => 'Bob', 'slug' => 'bob']);
        $theirs = $this->book('2026-12-02 09:00:00', Booking::CONFIRMED, $other);
        $this->book('2026-12-02 10:00:00');

        $this->actingAs($this->pro, 'sanctum');
        $this->getJson('/api/v1/bookings')->assertOk()->assertJsonCount(1);
        $this->patchJson("/api/v1/bookings/{$theirs->id}", ['status' => 'cancelled_by_pro'])->assertNotFound();
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/v1/bookings')->assertUnauthorized();
        $this->patchJson('/api/v1/bookings/1', ['status' => 'completed'])->assertUnauthorized();
    }

    public function test_professional_can_cancel_and_the_slot_is_freed(): void
    {
        $this->pro->availabilityRules()->create(['weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00']);
        $booking = $this->book('2026-12-02 09:00:00');

        $this->actingAs($this->pro, 'sanctum')->patchJson("/api/v1/bookings/{$booking->id}", ['status' => 'cancelled_by_pro'])
            ->assertOk()->assertJsonPath('status', 'cancelled_by_pro');

        $this->getJson("/api/v1/public/salon-ama/slots?service_id={$this->service->id}&date=2026-12-02")
            ->assertJsonFragment(['2026-12-02T09:00:00Z']);
    }

    public function test_pending_payment_can_be_cancelled_too(): void
    {
        $booking = $this->book('2026-12-02 09:00:00', Booking::PENDING_PAYMENT);

        $this->actingAs($this->pro, 'sanctum')->patchJson("/api/v1/bookings/{$booking->id}", ['status' => 'cancelled_by_pro'])->assertOk();
    }

    public function test_completed_and_no_show_only_after_the_appointment_started(): void
    {
        $past = $this->book('2026-11-30 09:00:00');
        $future = $this->book('2026-12-02 09:00:00');

        $this->actingAs($this->pro, 'sanctum');
        $this->patchJson("/api/v1/bookings/{$past->id}", ['status' => 'no_show'])->assertOk()->assertJsonPath('status', 'no_show');
        $this->patchJson("/api/v1/bookings/{$future->id}", ['status' => 'completed'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertSame('confirmed', $future->fresh()->status);
    }

    public function test_invalid_transitions_are_refused(): void
    {
        $this->actingAs($this->pro, 'sanctum');

        $done = $this->book('2026-11-30 09:00:00', Booking::COMPLETED);
        $this->patchJson("/api/v1/bookings/{$done->id}", ['status' => 'cancelled_by_pro'])->assertStatus(422);

        $pending = $this->book('2026-11-30 11:00:00', Booking::PENDING_PAYMENT);
        $this->patchJson("/api/v1/bookings/{$pending->id}", ['status' => 'completed'])->assertStatus(422);

        $expired = $this->book('2026-12-02 09:00:00', Booking::EXPIRED);
        $this->patchJson("/api/v1/bookings/{$expired->id}", ['status' => 'cancelled_by_pro'])->assertStatus(422);
    }

    public function test_professional_cannot_set_other_statuses(): void
    {
        $booking = $this->book('2026-12-02 09:00:00');

        $this->actingAs($this->pro, 'sanctum');
        foreach (['confirmed', 'expired', 'cancelled_by_customer', 'pending_payment', 'paid'] as $status) {
            $this->patchJson("/api/v1/bookings/{$booking->id}", ['status' => $status])->assertStatus(422)->assertJsonValidationErrors('status');
        }
        $this->patchJson('/api/v1/bookings/abc', ['status' => 'completed'])->assertNotFound();
    }
}
