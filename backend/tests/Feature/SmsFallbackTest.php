<?php

namespace Tests\Feature;

use App\Events\BookingConfirmed;
use App\Messaging\DeliveryStatus;
use App\Messaging\LogSmsProvider;
use App\Messaging\LogWhatsAppProvider;
use App\Messaging\MessageSendException;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Reminder;
use App\Services\Otp\LogOtpSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBookings;
use Tests\Support\RecordingSms;
use Tests\Support\RecordingWhatsApp;
use Tests\TestCase;

/** Règle métier n°5 (repli SMS) et webhook de statuts WhatsApp. Référence : mardi 2026-12-01 08:00 UTC. */
class SmsFallbackTest extends TestCase
{
    use CreatesBookings;
    use RefreshDatabase;

    private const CLIENT = '+2250700000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookings();
        $this->useRecordingMessaging();
    }

    private function confirm(): Booking
    {
        $booking = $this->makeBooking('2026-12-03 10:00:00', Booking::CONFIRMED);
        $this->makePayment($booking, Payment::SUCCEEDED);
        event(new BookingConfirmed($booking));

        return $booking;
    }

    private function row(Booking $booking, string $kind, string $channel): ?Reminder
    {
        return Reminder::where('booking_id', $booking->id)->where('kind', $kind)->where('channel', $channel)->first();
    }

    private function smsTexts(): array
    {
        return array_column(RecordingSms::$sent, 'text');
    }

    public function test_a_whatsapp_failure_falls_back_to_sms_at_once(): void
    {
        RecordingWhatsApp::$failFor = [self::CLIENT];

        $booking = $this->confirm();

        $whatsapp = $this->row($booking, 'confirmation', 'whatsapp');
        $this->assertSame('failed', $whatsapp->status);
        $this->assertSame('Fournisseur WhatsApp indisponible', $whatsapp->error);
        $sms = $this->row($booking, 'confirmation', 'sms');
        $this->assertSame('sent', $sms->status);
        $this->assertCount(1, RecordingSms::$sent);
        $this->assertSame(self::CLIENT, RecordingSms::$sent[0]['to']);
        $this->assertStringStartsWith('Bonjour Koné Awa, votre rendez-vous chez Salon Ama est confirmé', RecordingSms::$sent[0]['text']);
        // Le professionnel, lui, a bien reçu son message WhatsApp.
        $this->assertSame('sent', $this->row($booking, 'pro_new_booking', 'whatsapp')->status);
        $this->assertNull($this->row($booking, 'pro_new_booking', 'sms'));
    }

    public function test_no_delivery_status_after_5_minutes_falls_back_to_sms(): void
    {
        $booking = $this->confirm();
        $this->assertSame('sent', $this->row($booking, 'confirmation', 'whatsapp')->status);

        $this->travel(4)->minutes();
        $this->artisan('reminders:sms-fallback')->expectsOutput('0 SMS de repli créé(s).')->assertSuccessful();
        $this->assertSame([], RecordingSms::$sent);

        $this->travel(2)->minutes(); // 6 minutes sans statut de livraison
        $this->artisan('reminders:sms-fallback')->expectsOutput('2 SMS de repli créé(s).')->assertSuccessful();

        $this->assertSame('sent', $this->row($booking, 'confirmation', 'sms')->status);
        $this->assertCount(2, RecordingSms::$sent); // confirmation du client et alerte du professionnel
    }

    public function test_the_fallback_goes_out_at_the_5_minute_mark(): void
    {
        $this->confirm();

        $this->travel(5)->minutes();
        $this->artisan('reminders:sms-fallback');

        $this->assertCount(2, RecordingSms::$sent);
    }

    public function test_a_delivered_message_gets_no_sms(): void
    {
        $booking = $this->confirm();
        $this->row($booking, 'confirmation', 'whatsapp')->update(['status' => 'delivered']);
        $this->row($booking, 'pro_new_booking', 'whatsapp')->update(['status' => 'delivered']);

        $this->travel(10)->minutes();
        $this->artisan('reminders:sms-fallback');

        $this->assertSame([], RecordingSms::$sent);
    }

    public function test_the_fallback_runs_only_once_per_message(): void
    {
        $booking = $this->confirm();
        $this->travel(10)->minutes();

        $this->artisan('reminders:sms-fallback');
        $this->artisan('reminders:sms-fallback');
        $this->artisan('reminders:sms-fallback');

        $this->assertCount(2, RecordingSms::$sent);
        $this->assertSame(1, Reminder::where('booking_id', $booking->id)->where('kind', 'confirmation')->where('channel', 'sms')->count());
    }

    public function test_a_failing_sms_is_recorded_and_does_not_loop(): void
    {
        RecordingWhatsApp::$failAll = true;
        RecordingSms::$failAll = true;

        $booking = $this->confirm();

        $this->assertSame('failed', $this->row($booking, 'confirmation', 'whatsapp')->status);
        $sms = $this->row($booking, 'confirmation', 'sms');
        $this->assertSame('failed', $sms->status);
        $this->assertSame('Fournisseur SMS indisponible', $sms->error);

        $this->artisan('reminders:sms-fallback');
        $this->artisan('reminders:send');
        $this->assertSame(1, Reminder::where('booking_id', $booking->id)->where('kind', 'confirmation')->where('channel', 'sms')->count());
    }

    public function test_the_scheduled_reminders_also_fall_back_to_sms(): void
    {
        $booking = $this->confirm();
        $this->travelTo('2026-12-02 10:00:30');
        RecordingWhatsApp::$failAll = true;

        $this->artisan('reminders:send');

        $this->assertSame('failed', $this->row($booking, 'reminder_d1', 'whatsapp')->status);
        $this->assertSame('sent', $this->row($booking, 'reminder_d1', 'sms')->status);
        $this->assertStringContainsString('Rappel : vous avez rendez-vous demain', collect($this->smsTexts())->last());
    }

    // --- Webhook de statuts WhatsApp ---

    private function deliveryStatus(string $id, string $status, ?string $error = null)
    {
        return $this->postJson('/api/v1/webhooks/whatsapp', ['statuses' => [array_filter(['id' => $id, 'status' => $status, 'error' => $error])]]);
    }

    public function test_a_delivery_status_marks_the_message_delivered(): void
    {
        $booking = $this->confirm();
        $id = $this->row($booking, 'confirmation', 'whatsapp')->provider_message_id;

        $this->deliveryStatus($id, 'delivered')->assertOk();

        $this->assertSame('delivered', $this->row($booking, 'confirmation', 'whatsapp')->status);
        $this->travel(10)->minutes();
        $this->artisan('reminders:sms-fallback');
        $this->assertNull($this->row($booking, 'confirmation', 'sms'), 'Un message livré ne part pas en SMS');
    }

    public function test_a_failed_status_triggers_the_sms_fallback(): void
    {
        $booking = $this->confirm();
        $id = $this->row($booking, 'confirmation', 'whatsapp')->provider_message_id;

        $this->deliveryStatus($id, 'failed', 'Numéro non inscrit sur WhatsApp')->assertOk();

        $whatsapp = $this->row($booking, 'confirmation', 'whatsapp');
        $this->assertSame('failed', $whatsapp->status);
        $this->assertSame('Numéro non inscrit sur WhatsApp', $whatsapp->error);
        $this->assertSame('sent', $this->row($booking, 'confirmation', 'sms')->status);
    }

    public function test_a_later_failed_status_never_overwrites_a_delivered_message(): void
    {
        $booking = $this->confirm();
        $id = $this->row($booking, 'confirmation', 'whatsapp')->provider_message_id;

        $this->deliveryStatus($id, 'delivered');
        $this->deliveryStatus($id, 'failed', 'statut tardif');

        $this->assertSame('delivered', $this->row($booking, 'confirmation', 'whatsapp')->status);
        $this->assertNull($this->row($booking, 'confirmation', 'sms'));
    }

    public function test_the_same_failed_status_twice_sends_one_sms(): void
    {
        $booking = $this->confirm();
        $id = $this->row($booking, 'confirmation', 'whatsapp')->provider_message_id;

        $this->deliveryStatus($id, 'failed')->assertOk();
        $this->deliveryStatus($id, 'failed')->assertOk();

        $this->assertSame(1, Reminder::where('booking_id', $booking->id)->where('kind', 'confirmation')->where('channel', 'sms')->count());
    }

    public function test_an_unknown_message_id_answers_200_and_changes_nothing(): void
    {
        $booking = $this->confirm();

        $this->deliveryStatus('wamid_inconnu', 'failed')->assertOk();

        $this->assertSame('sent', $this->row($booking, 'confirmation', 'whatsapp')->status);
        $this->assertSame([], RecordingSms::$sent);
    }

    // --- Signature du pilote « log » (celui qui sert avant le choix du fournisseur) ---

    public function test_the_log_provider_webhook_requires_a_valid_signature(): void
    {
        config(['messaging.whatsapp.driver' => 'log', 'messaging.whatsapp.log_webhook_secret' => 'secret-test']);
        $booking = $this->confirm();
        $reminder = $this->row($booking, 'confirmation', 'whatsapp');
        $body = json_encode(['statuses' => [['id' => $reminder->provider_message_id, 'status' => 'delivered']]]);
        $post = fn (string $signature) => $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_WHATSAPP_SIGNATURE' => $signature,
        ], $body);

        $post('fausse')->assertStatus(400);
        $post('')->assertStatus(400);
        $this->assertSame('sent', $reminder->fresh()->status);

        $post(LogWhatsAppProvider::sign($body, 'secret-test'))->assertOk();
        $this->assertSame('delivered', $reminder->fresh()->status);
    }

    public function test_the_log_provider_webhook_is_refused_without_a_configured_secret(): void
    {
        config(['messaging.whatsapp.driver' => 'log', 'messaging.whatsapp.log_webhook_secret' => null]);
        $body = json_encode(['statuses' => []]);

        $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_WHATSAPP_SIGNATURE' => LogWhatsAppProvider::sign($body, ''),
        ], $body)->assertStatus(400);
    }

    // --- Garde-fous de production ---

    public function test_the_log_providers_are_refused_in_production(): void
    {
        $this->app['env'] = 'production';

        foreach ([LogWhatsAppProvider::class, LogSmsProvider::class] as $class) {
            try {
                new $class;
                $this->fail("$class doit être refusé en production");
            } catch (MessageSendException $e) {
                $this->assertStringContainsString('production', $e->getMessage());
            }
        }

        $this->expectException(\RuntimeException::class);
        (new LogOtpSender)->send('+2250700000001', '123456');
    }

    public function test_a_missing_provider_in_production_marks_the_message_failed_visibly(): void
    {
        config(['messaging.whatsapp.driver' => 'log', 'messaging.sms.driver' => 'log']);
        $this->app['env'] = 'production';

        $booking = $this->confirm();

        $this->assertSame('failed', $this->row($booking, 'confirmation', 'whatsapp')->status);
        $this->assertStringContainsString("Aucun fournisseur WhatsApp n'est configuré", $this->row($booking, 'confirmation', 'whatsapp')->error);
        $this->assertSame('failed', $this->row($booking, 'confirmation', 'sms')->status);
        $this->assertNotNull(DeliveryStatus::FAILED);
    }
}
