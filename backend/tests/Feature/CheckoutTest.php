<?php

namespace Tests\Feature;

use App\Events\BookingConfirmed;
use App\Models\Booking;
use App\Models\Payment;
use App\Payments\ChargeResult;
use App\Payments\FakePaymentProvider;
use App\Payments\InvalidWebhookSignature;
use App\Payments\PaymentEvent;
use App\Payments\PaymentManager;
use App\Payments\PaymentProcessor;
use App\Payments\PaymentProvider;
use App\Payments\PaymentProviderException;
use App\Payments\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreatesBookings;
use Tests\TestCase;

/** Création du paiement à la réservation, nouvel essai, suivi par jeton. Référence : mardi 2026-12-01 08:00 UTC. */
class CheckoutTest extends TestCase
{
    use CreatesBookings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookings();
    }

    private function book(array $override = [], ?string $slug = null)
    {
        return $this->postJson('/api/v1/public/'.($slug ?? 'salon-ama').'/bookings', array_replace_recursive([
            'service_id' => $this->service->id,
            'starts_at' => '2026-12-02T10:00:00Z',
            'customer' => ['name' => 'Koné Awa', 'phone' => '+2250700000000'],
            'operator' => 'wave',
        ], $override));
    }

    /** Remplace le fournisseur « fake » par un fournisseur dont le comportement est piloté par le test. */
    private function useProvider(?PaymentProviderException $failure): void
    {
        $this->app->bind(FakePaymentProvider::class, fn () => new class($failure) implements PaymentProvider
        {
            public function __construct(private ?PaymentProviderException $failure) {}

            public function createCharge(Booking $booking, string $operator, string $phone): ChargeResult
            {
                if ($this->failure) {
                    throw $this->failure;
                }

                return new ChargeResult('ref_'.bin2hex(random_bytes(4)), 'https://pay.example/'.$operator);
            }

            public function getStatus(string $providerRef): PaymentEvent
            {
                return new PaymentEvent($providerRef, PaymentStatus::Pending);
            }

            public function parseWebhook(Request $request): PaymentEvent
            {
                throw new InvalidWebhookSignature;
            }
        });
    }

    public function test_booking_creates_a_pending_payment_and_returns_the_checkout(): void
    {
        $response = $this->book()->assertCreated()
            ->assertJsonPath('status', 'pending_payment')
            ->assertJsonPath('payment.amount_xof', 3000)
            ->assertJsonStructure(['token', 'payment' => ['checkout_url', 'instructions']]);

        $payment = Payment::firstOrFail();
        $this->assertSame('pending', $payment->status);
        $this->assertSame(3000, $payment->amount_xof);
        $this->assertSame('wave', $payment->operator);
        $this->assertSame('fake', $payment->provider);
        $this->assertNotNull($payment->provider_ref);
        $this->assertSame($payment->booking_id, $response->json('booking_id'));
        $this->assertStringContainsString($payment->provider_ref, $response->json('payment.checkout_url'));
    }

    public function test_operator_is_required_when_there_is_a_deposit(): void
    {
        $this->postJson('/api/v1/public/salon-ama/bookings', [
            'service_id' => $this->service->id, 'starts_at' => '2026-12-02T10:00:00Z',
            'customer' => ['name' => 'Awa', 'phone' => '+2250700000000'],
        ])->assertStatus(422)->assertJsonValidationErrors('operator');

        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_service_without_deposit_is_confirmed_at_once_and_needs_no_payment(): void
    {
        Event::fake([BookingConfirmed::class]);
        $this->service->update(['deposit_xof' => 0]);

        $this->book(['operator' => null])->assertCreated()
            ->assertJsonPath('status', 'confirmed')->assertJsonPath('payment', null)->assertJsonPath('hold_expires_at', null);

        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('confirmed', Booking::firstOrFail()->status);
        Event::assertDispatched(BookingConfirmed::class);
    }

    public function test_provider_failure_frees_the_slot_and_answers_502(): void
    {
        $this->useProvider(new PaymentProviderException('Agrégateur injoignable'));

        $this->book()->assertStatus(502)->assertJsonPath('message', 'Le paiement est momentanément indisponible. Réessayez dans un instant.');

        $this->assertSame('expired', Booking::firstOrFail()->status);
        $this->assertSame('failed', Payment::firstOrFail()->status);
        // Le créneau est de nouveau réservable tout de suite.
        $this->useProvider(null);
        $this->book()->assertCreated();
    }

    public function test_provider_error_message_is_not_leaked_to_the_client(): void
    {
        $this->useProvider(new PaymentProviderException('clé API invalide : sk_live_secret'));

        $response = $this->book()->assertStatus(502);

        $this->assertStringNotContainsString('sk_live_secret', $response->getContent());
    }

    public function test_booking_view_by_token_follows_the_payment(): void
    {
        $token = $this->book()->json('token');

        $this->getJson("/api/v1/public/bookings/$token")->assertOk()
            ->assertJsonPath('status', 'pending_payment')->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('service.name', 'Coupe')->assertJsonPath('professional.slug', 'salon-ama')
            ->assertJsonMissingPath('cancel_token')->assertJsonMissingPath('professional.phone');

        $payment = Payment::firstOrFail();
        app(PaymentProcessor::class)->apply($payment->id, new PaymentEvent($payment->provider_ref, PaymentStatus::Succeeded, 3000), 'webhook');

        $this->getJson("/api/v1/public/bookings/$token")->assertJsonPath('status', 'confirmed')->assertJsonPath('payment_status', 'succeeded');
    }

    public function test_unknown_token_is_404(): void
    {
        $this->getJson('/api/v1/public/bookings/'.str_repeat('a', 64))->assertNotFound();
        $this->getJson('/api/v1/public/bookings/abc')->assertNotFound();
    }

    public function test_client_can_retry_after_a_failed_payment(): void
    {
        $token = $this->book()->json('token');
        $first = Payment::firstOrFail();
        app(PaymentProcessor::class)->apply($first->id, new PaymentEvent($first->provider_ref, PaymentStatus::Failed), 'webhook');

        $this->postJson("/api/v1/public/bookings/$token/payments", ['operator' => 'orange'])
            ->assertCreated()->assertJsonPath('amount_xof', 3000)->assertJsonStructure(['checkout_url']);

        $this->assertDatabaseCount('payments', 2);
        $this->assertSame('orange', Payment::orderByDesc('id')->first()->operator);
        $this->assertSame('pending_payment', Booking::firstOrFail()->status);
    }

    public function test_retry_is_refused_while_a_payment_is_pending(): void
    {
        $token = $this->book()->json('token');

        $this->postJson("/api/v1/public/bookings/$token/payments", ['operator' => 'wave'])->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_retry_is_refused_once_the_hold_is_over_or_the_booking_confirmed(): void
    {
        $token = $this->book()->json('token');
        Payment::firstOrFail()->update(['status' => 'failed']);

        $this->travelTo('2026-12-01 08:11:00'); // retenue de 10 minutes échue
        $this->postJson("/api/v1/public/bookings/$token/payments", ['operator' => 'wave'])->assertStatus(409);

        $this->travelTo('2026-12-01 08:05:00');
        Booking::firstOrFail()->update(['status' => 'confirmed']);
        $this->postJson("/api/v1/public/bookings/$token/payments", ['operator' => 'wave'])->assertStatus(409);
    }

    public function test_retry_validates_the_operator_and_reports_provider_failures(): void
    {
        $token = $this->book()->json('token');
        Payment::firstOrFail()->update(['status' => 'failed']);

        $this->postJson("/api/v1/public/bookings/$token/payments", ['operator' => 'paypal'])->assertStatus(422)->assertJsonValidationErrors('operator');

        $this->useProvider(new PaymentProviderException('hors ligne'));
        $this->postJson("/api/v1/public/bookings/$token/payments", ['operator' => 'wave'])->assertStatus(502);
        $this->assertSame('pending_payment', Booking::firstOrFail()->status); // le créneau reste retenu pour un nouvel essai
    }

    public function test_fake_provider_is_refused_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(PaymentProviderException::class);
        app(PaymentManager::class)->provider('fake');
    }

    public function test_dev_simulation_confirms_the_booking_like_a_webhook(): void
    {
        $token = $this->book()->json('token');
        $ref = Payment::firstOrFail()->provider_ref;

        $this->postJson("/api/v1/dev/fake-payments/$ref", ['status' => 'succeeded'])->assertOk()->assertJsonPath('status', 'succeeded');
        $this->getJson("/api/v1/public/bookings/$token")->assertJsonPath('status', 'confirmed');

        $this->postJson("/api/v1/dev/fake-payments/$ref", ['status' => 'bogus'])->assertStatus(422);
    }

    public function test_artisan_simulation_with_a_lost_webhook_is_recovered_by_the_reconciliation(): void
    {
        $this->book();
        $ref = Payment::firstOrFail()->provider_ref;

        $this->artisan('payments:simulate', ['ref' => $ref, 'status' => 'succeeded', '--lost-webhook' => true])->assertSuccessful();
        $this->assertSame('pending', Payment::firstOrFail()->status); // pas de webhook

        $this->travel(5)->minutes();
        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertSame('succeeded', Payment::firstOrFail()->status);
        $this->assertSame('confirmed', Booking::firstOrFail()->status);
    }
}
