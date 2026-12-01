<?php

namespace Tests\Feature;

use App\Models\Professional;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Les messages d'erreur sont lus par les utilisateurs : en français, jamais une clé brute (« validation.xxx »). */
class FrenchMessagesTest extends TestCase
{
    use RefreshDatabase;

    private function assertFrenchErrors($response): void
    {
        $response->assertStatus(422);
        $messages = collect($response->json('errors'))->flatten()->push($response->json('message'));

        $this->assertNotEmpty($messages);
        foreach ($messages as $message) {
            $this->assertStringNotContainsString('validation.', $message, "Clé de traduction manquante : $message");
            $this->assertStringNotContainsString(':attribute', strtolower($message));
        }
    }

    public function test_validation_messages_are_translated(): void
    {
        $pro = Professional::create(['phone' => '+2250700000001', 'name' => 'Ama', 'slug' => 'salon-ama']);
        $other = Professional::create(['phone' => '+2250700000002', 'name' => 'Bob', 'slug' => 'bob']);

        $this->assertFrenchErrors($this->postJson('/api/v1/auth/otp/request', ['phone' => 'abc']));
        $this->assertFrenchErrors($this->postJson('/api/v1/auth/otp/request', []));
        $this->assertFrenchErrors($this->postJson('/api/v1/auth/otp/verify', ['phone' => '+2250700000009', 'code' => '12']));

        $this->actingAs($pro, 'sanctum');
        $this->assertFrenchErrors($this->patchJson('/api/v1/me', ['slug' => 'bob', 'payout_operator' => 'paypal', 'name' => str_repeat('x', 200)]));
        $this->assertFrenchErrors($this->postJson('/api/v1/services', ['name' => 'X', 'duration_min' => 1, 'price_xof' => 10.5, 'deposit_xof' => -1]));
        $this->assertFrenchErrors($this->putJson('/api/v1/availability', ['rules' => [['weekday' => 9, 'start_time' => '9h', 'end_time' => '10:00']]]));
        $this->assertFrenchErrors($this->postJson('/api/v1/availability/exceptions', ['date' => 'demain', 'type' => 'autre']));
        $this->assertFrenchErrors($this->getJson('/api/v1/bookings?from=demain&status=paid'));
        $this->assertFrenchErrors($this->getJson('/api/v1/public/salon-ama/slots'));
        $this->assertFrenchErrors($this->postJson('/api/v1/public/salon-ama/bookings', ['customer' => ['phone' => '07']]));

        $this->assertNotNull($other);
    }

    public function test_a_translated_message_reads_well(): void
    {
        $this->postJson('/api/v1/auth/otp/request', ['phone' => 'abc'])
            ->assertStatus(422)
            ->assertJsonPath('errors.phone.0', "Le numéro de téléphone n'a pas un format valide.");
    }
}
