<?php

namespace Tests\Feature;

use App\Events\BookingConfirmed;
use App\Messaging\ReminderSender;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Reminder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBookings;
use Tests\Support\RecordingSms;
use Tests\Support\RecordingWhatsApp;
use Tests\TestCase;

/** Règle métier n°5 : rappels créés à la confirmation (J-1 et H-2), envoyés à l'heure, sans double envoi. */
class ReminderSchedulingTest extends TestCase
{
    use CreatesBookings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookings();
        $this->useRecordingMessaging();
    }

    private function confirm(string $startsAt = '2026-12-03 10:00:00'): Booking
    {
        $booking = $this->makeBooking($startsAt, Booking::CONFIRMED);
        $this->makePayment($booking, Payment::SUCCEEDED);
        event(new BookingConfirmed($booking));

        return $booking;
    }

    private function row(Booking $booking, string $kind, string $channel = 'whatsapp'): ?Reminder
    {
        return Reminder::where('booking_id', $booking->id)->where('kind', $kind)->where('channel', $channel)->orderByDesc('id')->first();
    }

    public function test_confirmation_creates_the_four_reminders_with_the_right_times(): void
    {
        $booking = $this->confirm('2026-12-03 10:00:00'); // dans 26 h

        $this->assertSame(4, Reminder::count());
        $this->assertSame('2026-12-02 10:00:00', $this->row($booking, 'reminder_d1')->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-03 08:00:00', $this->row($booking, 'reminder_h2')->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('whatsapp', $this->row($booking, 'reminder_d1')->channel);
    }

    public function test_confirmation_and_pro_alert_are_sent_immediately_the_reminders_are_not(): void
    {
        $booking = $this->confirm();

        $this->assertSame('sent', $this->row($booking, 'confirmation')->status);
        $this->assertSame('sent', $this->row($booking, 'pro_new_booking')->status);
        $this->assertSame('scheduled', $this->row($booking, 'reminder_d1')->status);
        $this->assertSame('scheduled', $this->row($booking, 'reminder_h2')->status);
        $this->assertCount(2, RecordingWhatsApp::$sent);
        $this->assertStringStartsWith('wamid_test_', $this->row($booking, 'confirmation')->provider_message_id);
    }

    public function test_confirmation_goes_to_the_client_and_the_alert_to_the_professional(): void
    {
        $this->pro->update(['whatsapp_number' => '+2250711111111']);
        $this->confirm();

        $client = RecordingWhatsApp::toNumber('+2250700000000');
        $this->assertCount(1, $client);
        $this->assertSame('booking_confirmation', $client[0]['template']);
        $this->assertSame(
            'Bonjour Koné Awa, votre rendez-vous chez Salon Ama est confirmé : Coupe, le jeudi 3 décembre 2026 à 10:00. Adresse : Cocody, Abidjan. Pour annuler ou reporter : '.config('app.frontend_url').'/rdv/'.Booking::firstOrFail()->cancel_token,
            $client[0]['text'],
        );

        $pro = RecordingWhatsApp::toNumber('+2250711111111'); // numéro WhatsApp du pro, pas son numéro de connexion
        $this->assertCount(1, $pro);
        $this->assertSame('pro_new_booking', $pro[0]['template']);
        $this->assertSame('Nouveau rendez-vous : Koné Awa, Coupe, le jeudi 3 décembre 2026 à 10:00. Acompte payé : 3000 FCFA.', $pro[0]['text']);
    }

    public function test_the_alert_falls_back_to_the_login_number_without_a_whatsapp_number(): void
    {
        $this->confirm();

        $this->assertCount(1, RecordingWhatsApp::toNumber('+2250700000001'));
    }

    public function test_a_booking_made_less_than_24h_ahead_has_no_d1_reminder(): void
    {
        $booking = $this->confirm('2026-12-02 06:00:00'); // dans 22 h

        $this->assertNull($this->row($booking, 'reminder_d1'));
        $this->assertNotNull($this->row($booking, 'reminder_h2'));
    }

    public function test_a_booking_made_less_than_2h_ahead_has_no_reminder_at_all(): void
    {
        $booking = $this->confirm('2026-12-01 09:00:00'); // dans 1 h

        $this->assertNull($this->row($booking, 'reminder_d1'));
        $this->assertNull($this->row($booking, 'reminder_h2'));
        $this->assertSame(2, Reminder::count());
    }

    public function test_reminders_leave_at_the_right_time_and_not_before(): void
    {
        $booking = $this->confirm('2026-12-03 10:00:00');

        $this->travelTo('2026-12-02 09:59:00');
        $this->artisan('reminders:send')->expectsOutput('Aucun message à envoyer.')->assertSuccessful();
        $this->assertSame('scheduled', $this->row($booking, 'reminder_d1')->status);

        $this->travelTo('2026-12-02 10:00:30');
        $this->artisan('reminders:send')->assertSuccessful();
        $d1 = $this->row($booking, 'reminder_d1');
        $this->assertSame('sent', $d1->status);
        $this->assertNotNull($d1->sent_at);
        $this->assertSame('Rappel : vous avez rendez-vous demain chez Salon Ama à 10:00 (Coupe). Pour annuler ou reporter : '.config('app.frontend_url').'/rdv/'.$booking->cancel_token, RecordingWhatsApp::toNumber('+2250700000000')[1]['text']);

        $this->travelTo('2026-12-03 08:00:30');
        $this->artisan('reminders:send')->assertSuccessful();
        $this->assertSame('sent', $this->row($booking, 'reminder_h2')->status);
        $this->assertSame('Rappel : votre rendez-vous chez Salon Ama est dans 2 heures, à 10:00. Adresse : Cocody, Abidjan', RecordingWhatsApp::toNumber('+2250700000000')[2]['text']);
    }

    public function test_the_job_running_twice_never_sends_twice(): void
    {
        $booking = $this->confirm();
        $this->travelTo('2026-12-02 10:05:00');

        $this->artisan('reminders:send');
        $this->artisan('reminders:send');
        $this->artisan('reminders:send');

        $this->assertCount(1, array_filter(RecordingWhatsApp::$sent, fn ($m) => $m['template'] === 'reminder_d1'));
        $this->assertSame(1, Reminder::where('booking_id', $booking->id)->where('kind', 'reminder_d1')->count());
    }

    public function test_delivering_the_same_reminder_twice_directly_sends_once(): void
    {
        $booking = $this->confirm();
        $reminder = $this->row($booking, 'reminder_d1');
        $this->travelTo('2026-12-02 10:05:00');

        $sender = app(ReminderSender::class);
        $this->assertSame('sent', $sender->deliver($reminder->id));
        $this->assertSame('skipped', $sender->deliver($reminder->id));
        $this->assertCount(1, array_filter(RecordingWhatsApp::$sent, fn ($m) => $m['template'] === 'reminder_d1'));
    }

    public function test_a_reminder_that_is_not_due_yet_is_never_sent(): void
    {
        $booking = $this->confirm();

        $this->assertSame('skipped', app(ReminderSender::class)->deliver($this->row($booking, 'reminder_d1')->id));
        $this->assertSame('scheduled', $this->row($booking, 'reminder_d1')->status);
    }

    public function test_reminders_of_a_booking_that_is_no_longer_confirmed_are_cancelled_not_sent(): void
    {
        $booking = $this->confirm();
        $booking->update(['status' => Booking::NO_SHOW]); // statut modifié hors des événements
        $this->travelTo('2026-12-02 10:05:00');

        $this->artisan('reminders:send');

        $d1 = $this->row($booking, 'reminder_d1');
        $this->assertSame('cancelled', $d1->status);
        $this->assertSame("Le rendez-vous n'est plus confirmé", $d1->error);
        $this->assertCount(2, RecordingWhatsApp::$sent); // seulement la confirmation et l'alerte du départ
    }

    public function test_a_stale_reminder_after_the_appointment_is_cancelled(): void
    {
        // Planificateur arrêté pendant des jours : on n'envoie pas un « rappel » pour un rendez-vous passé.
        $booking = $this->confirm();
        $this->travelTo('2026-12-04 08:00:00');

        $this->artisan('reminders:send');

        $this->assertSame('cancelled', $this->row($booking, 'reminder_h2')->status);
        $this->assertSame('Le rendez-vous est passé', $this->row($booking, 'reminder_h2')->error);
    }

    public function test_confirming_twice_does_not_duplicate_pending_reminders(): void
    {
        $booking = $this->confirm();
        event(new BookingConfirmed($booking));

        $this->assertSame(1, Reminder::where('kind', 'reminder_d1')->count());
        $this->assertSame(1, Reminder::where('kind', 'reminder_h2')->count());
    }

    public function test_a_failure_while_planning_never_breaks_the_business_operation(): void
    {
        $booking = $this->makeBooking('2026-12-03 10:00:00', Booking::CONFIRMED);
        $booking->delete(); // la ligne a disparu : la planification échoue

        event(new BookingConfirmed($booking)); // ne doit pas lever d'exception

        $this->assertSame(0, Reminder::count());
    }

    public function test_the_reminder_jobs_are_scheduled_every_minute(): void
    {
        $events = collect(app(Schedule::class)->events());

        foreach (['reminders:send', 'reminders:sms-fallback'] as $command) {
            $event = $events->first(fn ($e) => str_contains($e->command, $command));
            $this->assertNotNull($event, "$command doit être planifiée");
            $this->assertSame('* * * * *', $event->expression);
        }
        $this->assertSame([], RecordingSms::$sent);
    }
}
