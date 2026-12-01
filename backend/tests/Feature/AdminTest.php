<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Professional;
use App\Models\Reminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBookings;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use CreatesBookings;
    use RefreshDatabase;

    private Professional $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookings();
        $this->admin = Professional::create(['phone' => '+2250799999999', 'name' => 'Admin', 'slug' => 'admin-plateforme']);
        config(['auth.admin_phones' => ['+2250799999999']]);
    }

    public function test_admin_routes_are_closed_to_other_professionals_and_guests(): void
    {
        $this->getJson('/api/v1/admin/payments')->assertUnauthorized();

        $this->actingAs($this->pro, 'sanctum');
        $this->getJson('/api/v1/admin/payments')->assertForbidden();
        $this->getJson('/api/v1/admin/professionals')->assertForbidden();
        $this->postJson('/api/v1/admin/payments/1/refunded')->assertForbidden();
        $this->patchJson("/api/v1/admin/professionals/{$this->pro->id}", ['status' => 'suspended'])->assertForbidden();
    }

    public function test_me_tells_the_frontend_whether_the_account_is_an_admin(): void
    {
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/me')->assertOk()->assertJsonPath('is_admin', true);
        $this->actingAs($this->pro, 'sanctum')->getJson('/api/v1/me')->assertOk()->assertJsonPath('is_admin', false);
        $this->actingAs($this->pro, 'sanctum')->patchJson('/api/v1/me', ['address' => 'Plateau'])->assertJsonPath('is_admin', false);
    }

    public function test_no_admin_is_configured_by_default(): void
    {
        config(['auth.admin_phones' => []]);

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/admin/payments')->assertForbidden();
    }

    public function test_admin_lists_payments_to_refund_by_default(): void
    {
        $this->makePayment($this->makeBooking('2026-12-02 10:00:00'), Payment::REFUND_DUE, 'ref_a');
        $this->makePayment($this->makeBooking('2026-12-02 12:00:00'), Payment::SUCCEEDED, 'ref_b');

        $this->actingAs($this->admin, 'sanctum');
        $this->getJson('/api/v1/admin/payments')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.provider_ref', 'ref_a')->assertJsonPath('0.booking.customer.name', 'Koné Awa')
            ->assertJsonPath('0.booking.professional', 'Salon Ama');
        $this->getJson('/api/v1/admin/payments?status=succeeded')->assertJsonCount(1)->assertJsonPath('0.provider_ref', 'ref_b');
        $this->getJson('/api/v1/admin/payments?status=bogus')->assertStatus(422);
    }

    public function test_admin_follows_the_failed_notifications(): void
    {
        $booking = $this->makeBooking('2026-12-03 10:00:00', 'confirmed');
        $failed = Reminder::create(['booking_id' => $booking->id, 'channel' => 'whatsapp', 'kind' => 'confirmation', 'scheduled_at' => now(), 'status' => 'failed', 'error' => 'Numéro non inscrit']);
        Reminder::create(['booking_id' => $booking->id, 'channel' => 'sms', 'kind' => 'confirmation', 'scheduled_at' => now(), 'status' => 'sent']);

        $this->actingAs($this->pro, 'sanctum')->getJson('/api/v1/admin/reminders')->assertForbidden();

        $this->actingAs($this->admin, 'sanctum');
        $this->getJson('/api/v1/admin/reminders')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $failed->id)->assertJsonPath('0.error', 'Numéro non inscrit')
            ->assertJsonPath('0.booking.customer.name', 'Koné Awa')->assertJsonPath('0.booking.professional', 'Salon Ama');
        $this->getJson('/api/v1/admin/reminders?status=sent')->assertJsonCount(1)->assertJsonPath('0.channel', 'sms');
        $this->getJson('/api/v1/admin/reminders?status=bogus')->assertStatus(422);
    }

    public function test_admin_marks_a_manual_refund_and_it_is_logged(): void
    {
        $payment = $this->makePayment($this->makeBooking(), Payment::REFUND_DUE);

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/payments/{$payment->id}/refunded")
            ->assertOk()->assertJsonPath('status', 'refunded');

        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('admin', $payment->fresh()->raw_payload[0]['source']);
    }

    public function test_only_a_refund_due_payment_can_be_marked_refunded(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        foreach ([Payment::PENDING, Payment::SUCCEEDED, Payment::FAILED, Payment::REFUNDED] as $i => $status) {
            $payment = $this->makePayment($this->makeBooking('2026-12-0'.($i + 3).' 10:00:00'), $status, "ref_$i");
            $this->postJson("/api/v1/admin/payments/{$payment->id}/refunded")->assertStatus(422);
            $this->assertSame($status, $payment->fresh()->status);
        }
        $this->postJson('/api/v1/admin/payments/abc/refunded')->assertNotFound();
        $this->postJson('/api/v1/admin/payments/99999/refunded')->assertNotFound();
    }

    public function test_admin_suspends_a_professional_which_revokes_tokens_and_hides_the_page(): void
    {
        $token = $this->pro->createToken('api')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();

        $this->actingAs($this->admin, 'sanctum')->patchJson("/api/v1/admin/professionals/{$this->pro->id}", ['status' => 'suspended'])
            ->assertOk()->assertJsonPath('status', 'suspended');

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->getJson('/api/v1/public/salon-ama')->assertNotFound();

        $this->patchJson("/api/v1/admin/professionals/{$this->pro->id}", ['status' => 'active'])->assertOk();
        $this->getJson('/api/v1/public/salon-ama')->assertOk();
    }

    public function test_an_admin_cannot_be_suspended_and_status_is_validated(): void
    {
        $this->actingAs($this->admin, 'sanctum');

        $this->patchJson("/api/v1/admin/professionals/{$this->admin->id}", ['status' => 'suspended'])->assertStatus(422);
        $this->patchJson("/api/v1/admin/professionals/{$this->pro->id}", ['status' => 'banni'])->assertStatus(422);
        $this->getJson('/api/v1/admin/professionals')->assertOk()->assertJsonCount(2);
    }
}
