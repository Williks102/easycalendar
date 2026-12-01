<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Professional;
use App\Models\Service;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Routes publiques : profil, créneaux, création de rendez-vous. Référence : mardi 2026-12-01 08:00 UTC. */
class PublicBookingTest extends TestCase
{
    use RefreshDatabase;

    private Professional $pro;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 08:00:00');

        $this->pro = Professional::create(['phone' => '+2250700000001', 'name' => 'Ama', 'slug' => 'salon-ama', 'business_name' => 'Salon Ama']);
        $this->service = $this->pro->services()->create([
            'name' => 'Coupe', 'duration_min' => 60, 'price_xof' => 10000, 'deposit_xof' => 3000, 'buffer_min' => 15,
        ]);
        $this->pro->availabilityRules()->create(['weekday' => 2, 'start_time' => '09:00', 'end_time' => '13:00']); // mercredi
    }

    private function payload(array $override = []): array
    {
        return array_replace_recursive([
            'service_id' => $this->service->id,
            'starts_at' => '2026-12-02T09:30:00Z',
            'customer' => ['name' => 'Koné Awa', 'phone' => '+2250700000000'],
            'operator' => 'wave',
        ], $override);
    }

    public function test_profile_lists_active_services_and_hides_private_data(): void
    {
        $this->pro->services()->create(['name' => 'Caché', 'duration_min' => 30, 'price_xof' => 1000, 'deposit_xof' => 0, 'is_active' => false]);

        $response = $this->getJson('/api/v1/public/salon-ama')->assertOk()
            ->assertJsonPath('business_name', 'Salon Ama')->assertJsonCount(1, 'services')
            ->assertJsonPath('services.0.name', 'Coupe');

        $this->assertStringNotContainsString('+2250700000001', $response->getContent());
        $this->assertArrayNotHasKey('phone', $response->json());
    }

    public function test_unknown_or_suspended_professional_is_404(): void
    {
        $this->getJson('/api/v1/public/inconnu')->assertNotFound();

        $this->pro->update(['status' => 'suspended']);
        $this->getJson('/api/v1/public/salon-ama')->assertNotFound();
        $this->getJson("/api/v1/public/salon-ama/slots?service_id={$this->service->id}&date=2026-12-02")->assertNotFound();
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload())->assertNotFound();
    }

    public function test_slots_are_returned_in_utc_with_the_professional_timezone(): void
    {
        $this->getJson("/api/v1/public/salon-ama/slots?service_id={$this->service->id}&date=2026-12-02")
            ->assertOk()->assertJsonPath('timezone', 'Africa/Abidjan')->assertJsonPath('date', '2026-12-02')
            ->assertJsonPath('slots.0', '2026-12-02T09:00:00Z')
            ->assertJsonCount(7, 'slots'); // 09:00 ... 12:00 : 60 min dans 09:00-13:00, pas de 30 min
    }

    public function test_slots_validate_their_input(): void
    {
        $base = '/api/v1/public/salon-ama/slots';
        $this->getJson($base)->assertStatus(422)->assertJsonValidationErrors(['service_id', 'date']);
        $this->getJson("$base?service_id={$this->service->id}&date=02-12-2026")->assertStatus(422);
        $this->getJson("$base?service_id={$this->service->id}&date=2026-11-30")->assertStatus(422)->assertJsonValidationErrors('date');
        $this->getJson("$base?service_id={$this->service->id}&date=2027-06-01")->assertStatus(422)->assertJsonValidationErrors('date');
        $this->getJson("$base?service_id=999999&date=2026-12-02")->assertNotFound();
    }

    public function test_slots_of_an_inactive_service_or_another_professional_are_404(): void
    {
        $this->service->update(['is_active' => false]);
        $this->getJson("/api/v1/public/salon-ama/slots?service_id={$this->service->id}&date=2026-12-02")->assertNotFound();

        $other = Professional::create(['phone' => '+2250700000002', 'name' => 'Bob', 'slug' => 'bob']);
        $theirs = $other->services()->create(['name' => 'X', 'duration_min' => 30, 'price_xof' => 1000, 'deposit_xof' => 0]);
        $this->getJson("/api/v1/public/salon-ama/slots?service_id={$theirs->id}&date=2026-12-02")->assertNotFound();
    }

    public function test_booking_creates_a_held_pending_payment(): void
    {
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload())
            ->assertCreated()
            ->assertJsonPath('status', 'pending_payment')
            ->assertJsonPath('starts_at', '2026-12-02T09:30:00Z')
            ->assertJsonPath('ends_at', '2026-12-02T10:30:00Z')
            ->assertJsonPath('hold_expires_at', '2026-12-01T08:10:00Z') // maintenant + 10 minutes
            ->assertJsonPath('deposit_xof', 3000)
            ->assertJsonPath('payment.amount_xof', 3000)
            ->assertJsonStructure(['token', 'payment' => ['checkout_url', 'instructions']])
            ->assertJsonMissingPath('cancel_token');

        $booking = Booking::firstOrFail();
        $this->assertSame('2026-12-02 10:45:00', $booking->blocked_until->utc()->format('Y-m-d H:i:s')); // fin + tampon 15 min
        $this->assertSame(64, strlen($booking->cancel_token));
        $this->assertDatabaseHas('customers', ['name' => 'Koné Awa', 'phone_whatsapp' => '+2250700000000']);
    }

    public function test_the_held_slot_disappears_from_the_free_slots(): void
    {
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload())->assertCreated();

        $slots = $this->getJson("/api/v1/public/salon-ama/slots?service_id={$this->service->id}&date=2026-12-02")->json('slots');

        $this->assertNotContains('2026-12-02T09:30:00Z', $slots);
        $this->assertNotContains('2026-12-02T10:00:00Z', $slots); // chevauche 09:30-10:45
        $this->assertContains('2026-12-02T11:00:00Z', $slots);
    }

    public function test_second_booking_of_the_same_slot_gets_409(): void
    {
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload())->assertCreated();

        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['customer' => ['name' => 'Autre', 'phone' => '+2250700000009']]))
            ->assertStatus(409);

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_overlapping_slot_gets_409(): void
    {
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload())->assertCreated();

        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['starts_at' => '2026-12-02T10:00:00Z']))->assertStatus(409);
    }

    public function test_abandoned_hold_frees_the_slot_for_the_next_customer(): void
    {
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload())->assertCreated();

        Carbon::setTestNow('2026-12-01 08:11:00'); // 11 minutes plus tard : retenue expirée, non payée

        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['customer' => ['name' => 'Autre', 'phone' => '+2250700000009']]))
            ->assertCreated();

        $this->assertSame(['expired', 'pending_payment'], Booking::orderBy('id')->pluck('status')->all());
    }

    public function test_slot_outside_the_schedule_is_422(): void
    {
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['starts_at' => '2026-12-02T06:00:00Z']))
            ->assertStatus(422)->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['starts_at' => '2026-12-02T09:10:00Z']))
            ->assertStatus(422); // hors du pas de 30 minutes
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['starts_at' => '2026-12-03T09:00:00Z']))
            ->assertStatus(422); // jeudi : pas d'horaires

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_slot_too_close_or_in_the_past_is_422(): void
    {
        Carbon::setTestNow('2026-12-02 08:00:00'); // mercredi, délai minimum de 2 h

        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['starts_at' => '2026-12-02T09:30:00Z']))->assertStatus(422);
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['starts_at' => '2026-12-02T10:00:00Z']))->assertCreated();
    }

    public function test_booking_input_is_validated(): void
    {
        $this->postJson('/api/v1/public/salon-ama/bookings', [])->assertStatus(422)
            ->assertJsonValidationErrors(['service_id', 'starts_at', 'customer']);
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['customer' => ['phone' => '0700000000']]))
            ->assertStatus(422)->assertJsonValidationErrors('customer.phone');
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['operator' => 'paypal']))
            ->assertStatus(422)->assertJsonValidationErrors('operator');
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['starts_at' => '2026-12-02 09:30']))
            ->assertStatus(422)->assertJsonValidationErrors('starts_at');
    }

    public function test_returning_customer_is_reused(): void
    {
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload())->assertCreated();
        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['starts_at' => '2026-12-02T12:00:00Z', 'customer' => ['name' => 'Awa K.']]))->assertCreated();

        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseHas('customers', ['name' => 'Awa K.']);
    }

    public function test_booking_requests_are_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload(['starts_at' => '2026-12-02T10:00:00Z']));
        }

        $this->postJson('/api/v1/public/salon-ama/bookings', $this->payload())->assertStatus(429);
    }
}
