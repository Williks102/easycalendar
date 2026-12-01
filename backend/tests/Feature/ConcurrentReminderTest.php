<?php

namespace Tests\Feature;

use App\Messaging\ReminderSender;
use App\Messaging\WhatsAppProvider;
use App\Models\Booking;
use App\Models\Reminder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesBookings;
use Tests\Concerns\RunsInParallel;
use Tests\TestCase;

/** « Pas de double envoi si la tâche tourne deux fois » : plusieurs processus, un seul message. */
class ConcurrentReminderTest extends TestCase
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

    public function test_the_same_due_reminder_delivered_by_several_processes_is_sent_once(): void
    {
        $booking = $this->makeBooking('2026-12-03 10:00:00', Booking::CONFIRMED);
        $reminder = Reminder::create(['booking_id' => $booking->id, 'channel' => 'whatsapp', 'kind' => 'reminder_d1', 'scheduled_at' => '2026-12-01 07:00:00', 'status' => 'scheduled']);
        config(['messaging.whatsapp.driver' => 'log']); // journalise le texte dans le processus enfant

        // Le double compte les envois dans un fichier partagé : chaque processus a sa propre mémoire.
        $counter = sys_get_temp_dir().'/reminder-sends-'.bin2hex(random_bytes(4));
        file_put_contents($counter, '');

        $results = $this->runInParallel(6, function (int $i) use ($reminder, $counter) {
            config(['messaging.whatsapp.drivers.counting' => CountingWhatsApp::class, 'messaging.whatsapp.driver' => 'counting']);
            CountingWhatsApp::$file = $counter;

            return app(ReminderSender::class)->deliver($reminder->id);
        });

        $sends = strlen((string) file_get_contents($counter));
        @unlink($counter);

        $this->assertSame(1, $sends, 'Un seul envoi réel : '.json_encode($results));
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r === 'sent')), json_encode($results));
        $this->assertSame('sent', $reminder->fresh()->status);
    }
}

/** Compte chaque envoi en ajoutant un octet à un fichier (partagé entre les processus). */
class CountingWhatsApp implements WhatsAppProvider
{
    public static string $file;

    public function send(string $to, string $template, array $params, string $text): string
    {
        file_put_contents(self::$file, 'x', FILE_APPEND | LOCK_EX);
        usleep(200_000); // laisse aux autres processus le temps d'arriver pendant l'envoi

        return 'wamid_concurrent';
    }

    public function parseStatusWebhook(Request $request): array
    {
        return [];
    }
}
