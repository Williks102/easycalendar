<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Professional;
use App\Services\Booking\BookingService;
use App\Services\Booking\SlotUnavailableException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Règle métier n°1 : deux clients ne peuvent jamais réserver le même créneau.
 *
 * Vrais processus parallèles (pcntl_fork), chacun avec sa propre connexion PostgreSQL, qui
 * réservent le même créneau au même instant. Pas de transaction de test : les lignes doivent
 * être validées pour être visibles des processus enfants (DatabaseTruncation).
 */
class ConcurrentBookingTest extends TestCase
{
    use DatabaseTruncation;

    private const WORKERS = 8;

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl et posix sont requis pour le test de concurrence.');
        }
    }

    /** Les lignes de ce test sont validées (pas de transaction) : on les retire pour ne pas gêner les autres tests. */
    protected function tearDown(): void
    {
        DB::statement('TRUNCATE professionals, services, availability_rules, availability_exceptions, customers, bookings, payments, reminders RESTART IDENTITY CASCADE');

        parent::tearDown();
    }

    public function test_concurrent_requests_for_the_same_slot_create_exactly_one_booking(): void
    {
        $pro = Professional::create(['phone' => '+2250700000001', 'name' => 'Ama', 'slug' => 'salon-ama']);
        $service = $pro->services()->create(['name' => 'Coupe', 'duration_min' => 60, 'price_xof' => 10000, 'deposit_xof' => 3000, 'buffer_min' => 15]);
        $pro->availabilityRules()->create(['weekday' => (int) CarbonImmutable::now()->addDays(3)->dayOfWeekIso - 1, 'start_time' => '00:00', 'end_time' => '23:30']);
        $startsAt = CarbonImmutable::now('UTC')->addDays(3)->setTime(10, 0);

        $dir = sys_get_temp_dir().'/booking-race-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $startAt = microtime(true) + 1.5; // tous les enfants partent au même instant

        $pids = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'fork impossible');

            if ($pid === 0) {
                $this->runWorker($i, $dir, $startAt, $pro->id, $service->id, $startsAt);
            }
            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $results = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $results[] = trim((string) @file_get_contents("$dir/$i"));
            @unlink("$dir/$i");
        }
        @rmdir($dir);

        $counts = array_count_values($results);
        $this->assertSame(1, $counts['created'] ?? 0, 'Un seul rendez-vous doit être créé : '.json_encode($counts));
        $this->assertSame(self::WORKERS - 1, $counts['conflict'] ?? 0, 'Les autres doivent recevoir un conflit : '.json_encode($counts));
        $this->assertSame(1, Booking::where('professional_id', $pro->id)->count());
    }

    /** Code du processus enfant : ne retourne jamais, se termine sans fermer la connexion du parent. */
    private function runWorker(int $i, string $dir, float $startAt, int $proId, int $serviceId, CarbonImmutable $startsAt): never
    {
        $result = 'error';
        try {
            // Connexion propre à l'enfant : on ne touche pas à celle, partagée, du parent.
            config(['database.connections.worker' => config('database.connections.'.config('database.default'))]);
            DB::setDefaultConnection('worker');

            $pro = Professional::findOrFail($proId);
            $service = $pro->services()->findOrFail($serviceId);

            while (microtime(true) < $startAt) {
                usleep(500);
            }

            try {
                app(BookingService::class)->create($pro, $service, $startsAt, ['name' => "Client $i", 'phone' => '+22507000001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
                $result = 'created';
            } catch (SlotUnavailableException) {
                $result = 'conflict';
            }
        } catch (\Throwable $e) {
            $result = 'error: '.$e->getMessage();
        }

        file_put_contents("$dir/$i", $result);
        // SIGKILL : évite les destructeurs, qui fermeraient la connexion héritée du parent.
        posix_kill(getmypid(), SIGKILL);
        exit(1);
    }
}
