<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\Professional;
use App\Services\Booking\BookingService;
use App\Services\Booking\SlotUnavailableException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsInParallel;
use Tests\TestCase;

/**
 * Règle métier n°1 : deux clients ne peuvent jamais réserver le même créneau.
 *
 * Vrais processus parallèles, chacun avec sa propre connexion PostgreSQL, qui réservent le même
 * créneau au même instant. Pas de transaction de test (DatabaseTruncation).
 */
class ConcurrentBookingTest extends TestCase
{
    use DatabaseTruncation;
    use RunsInParallel;

    private const WORKERS = 8;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessForkIsAvailable();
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

        $results = $this->runInParallel(self::WORKERS, function (int $i) use ($pro, $service, $startsAt) {
            $pro = Professional::findOrFail($pro->id);
            $service = $pro->services()->findOrFail($service->id);

            try {
                app(BookingService::class)->create($pro, $service, $startsAt, ['name' => "Client $i", 'phone' => '+22507000001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)], 'wave');

                return 'created';
            } catch (SlotUnavailableException) {
                return 'conflict';
            }
        });

        $counts = array_count_values($results);
        $this->assertSame(1, $counts['created'] ?? 0, 'Un seul rendez-vous doit être créé : '.json_encode($counts));
        $this->assertSame(self::WORKERS - 1, $counts['conflict'] ?? 0, 'Les autres doivent recevoir un conflit : '.json_encode($counts));
        $this->assertSame(1, Booking::where('professional_id', $pro->id)->count());
        $this->assertSame(1, Payment::count(), 'Une seule ligne de paiement : celle du rendez-vous créé');
    }
}
