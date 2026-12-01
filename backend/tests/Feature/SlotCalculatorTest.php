<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Service;
use App\Services\Booking\SlotCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Calcul des créneaux libres (docs/SPEC.md, section 4).
 * Référence : mardi 2026-12-01 08:00 UTC ; le mercredi 2026-12-02 est le jour testé.
 */
class SlotCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-12-01 08:00:00';

    private const WEDNESDAY = '2026-12-02';

    private Professional $pro;

    private Service $service;

    private SlotCalculator $calc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calc = new SlotCalculator;
        $this->pro = Professional::create(['phone' => '+2250700000001', 'name' => 'Ama', 'slug' => 'salon-ama']);
        $this->service = $this->pro->services()->create([
            'name' => 'Coupe', 'duration_min' => 60, 'price_xof' => 10000, 'deposit_xof' => 3000, 'buffer_min' => 0,
        ]);
        // Mercredi = 2 (0 = lundi), 09:00-12:00
        $this->pro->availabilityRules()->create(['weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00']);
    }

    private function free(?Service $service = null, string $date = self::WEDNESDAY, ?Professional $pro = null): array
    {
        return array_map(
            fn (CarbonImmutable $s) => $s->format('H:i'),
            $this->calc->freeSlots($pro ?? $this->pro, $service ?? $this->service, $date, CarbonImmutable::parse(self::NOW, 'UTC')),
        );
    }

    private function book(string $startsAt, string $endsAt, string $blockedUntil, string $status = Booking::CONFIRMED, ?string $hold = null): Booking
    {
        return Booking::create([
            'professional_id' => $this->pro->id, 'service_id' => $this->service->id,
            'customer_id' => Customer::firstOrCreate(['phone_whatsapp' => '+2250700000000'], ['name' => 'Awa'])->id,
            'starts_at' => $startsAt, 'ends_at' => $endsAt, 'blocked_until' => $blockedUntil,
            'status' => $status, 'hold_expires_at' => $hold, 'cancel_token' => bin2hex(random_bytes(8)),
        ]);
    }

    public function test_slots_follow_the_step_and_the_service_must_fit_in_the_range(): void
    {
        // 60 min dans 09:00-12:00, pas de 30 : le dernier départ est 11:00.
        $this->assertSame(['09:00', '09:30', '10:00', '10:30', '11:00'], $this->free());
    }

    public function test_a_longer_service_has_fewer_slots(): void
    {
        $long = $this->pro->services()->create(['name' => 'Soin', 'duration_min' => 90, 'price_xof' => 20000, 'deposit_xof' => 5000]);

        $this->assertSame(['09:00', '09:30', '10:00', '10:30'], $this->free($long));
    }

    public function test_service_longer_than_the_range_has_no_slot(): void
    {
        $long = $this->pro->services()->create(['name' => 'Long', 'duration_min' => 240, 'price_xof' => 1000, 'deposit_xof' => 0]);

        $this->assertSame([], $this->free($long));
    }

    public function test_day_without_rules_has_no_slot(): void
    {
        $this->assertSame([], $this->free(null, '2026-12-03')); // jeudi
    }

    public function test_two_ranges_in_a_day(): void
    {
        $this->pro->availabilityRules()->create(['weekday' => 2, 'start_time' => '14:00', 'end_time' => '15:30']);

        $this->assertSame(['09:00', '09:30', '10:00', '10:30', '11:00', '14:00', '14:30'], $this->free());
    }

    public function test_closed_exception_removes_all_slots(): void
    {
        $this->pro->availabilityExceptions()->create(['date' => self::WEDNESDAY, 'type' => 'closed']);

        $this->assertSame([], $this->free());
    }

    public function test_custom_exception_replaces_the_weekly_rules(): void
    {
        $this->pro->availabilityExceptions()->create(['date' => self::WEDNESDAY, 'type' => 'custom', 'start_time' => '15:00', 'end_time' => '17:00']);

        $this->assertSame(['15:00', '15:30', '16:00'], $this->free());
    }

    public function test_confirmed_booking_blocks_overlapping_slots(): void
    {
        $this->book('2026-12-02 10:00:00', '2026-12-02 11:00:00', '2026-12-02 11:00:00');

        // 09:30 et 10:00 et 10:30 chevauchent 10:00-11:00 ; 09:00 finit à 10:00, 11:00 commence à 11:00.
        $this->assertSame(['09:00', '11:00'], $this->free());
    }

    public function test_buffer_after_a_booking_is_blocked(): void
    {
        $this->service->update(['buffer_min' => 30]);
        $this->book('2026-12-02 09:00:00', '2026-12-02 10:00:00', '2026-12-02 10:30:00');

        // 10:00 tombe dans le tampon ; 10:30 est libre. 11:00 est libre.
        $this->assertSame(['10:30', '11:00'], $this->free());
    }

    public function test_buffer_of_the_new_service_counts_before_the_next_booking(): void
    {
        $this->service->update(['buffer_min' => 30]);
        $this->book('2026-12-02 11:00:00', '2026-12-02 12:00:00', '2026-12-02 12:30:00');

        // Un créneau à 10:00 occupe 10:00-11:30 (durée + tampon) : il chevauche 11:00.
        $this->assertSame(['09:00', '09:30'], $this->free());
    }

    public function test_pending_payment_blocks_only_while_the_hold_is_valid(): void
    {
        $this->book('2026-12-02 09:00:00', '2026-12-02 10:00:00', '2026-12-02 10:00:00', Booking::PENDING_PAYMENT, '2026-12-01 08:05:00');
        $this->assertNotContains('09:00', $this->free());

        // Retenue expirée (avant « maintenant » = 08:00) : le créneau est de nouveau libre.
        Booking::query()->update(['hold_expires_at' => '2026-12-01 07:59:00']);
        $this->assertContains('09:00', $this->free());
    }

    /** Seuls `confirmed` et `pending_payment` non expiré occupent un créneau (SPEC section 4, règle 3). */
    #[DataProvider('inactiveStatuses')]
    public function test_inactive_bookings_do_not_block(string $status): void
    {
        $this->book('2026-12-02 09:00:00', '2026-12-02 10:00:00', '2026-12-02 10:00:00', $status);

        $this->assertContains('09:00', $this->free());
    }

    public static function inactiveStatuses(): array
    {
        return [['cancelled_by_customer'], ['cancelled_by_pro'], ['expired'], ['completed'], ['no_show']];
    }

    public function test_another_professionals_bookings_do_not_block(): void
    {
        $other = Professional::create(['phone' => '+2250700000002', 'name' => 'Bob', 'slug' => 'bob']);
        $service = $other->services()->create(['name' => 'X', 'duration_min' => 60, 'price_xof' => 1000, 'deposit_xof' => 0]);
        Booking::create([
            'professional_id' => $other->id, 'service_id' => $service->id,
            'customer_id' => Customer::create(['name' => 'A', 'phone_whatsapp' => '+2250700000003'])->id,
            'starts_at' => '2026-12-02 09:00:00', 'ends_at' => '2026-12-02 10:00:00', 'blocked_until' => '2026-12-02 10:00:00',
            'status' => 'confirmed', 'cancel_token' => 'x',
        ]);

        $this->assertContains('09:00', $this->free());
    }

    public function test_minimum_notice_removes_slots_that_are_too_close(): void
    {
        // « Maintenant » = mercredi 08:00 ; délai minimum de 2 h -> premier créneau possible : 10:00.
        $slots = array_map(
            fn ($s) => $s->format('H:i'),
            $this->calc->freeSlots($this->pro, $this->service, self::WEDNESDAY, CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC')),
        );

        $this->assertSame(['10:00', '10:30', '11:00'], $slots);
    }

    public function test_past_slots_are_removed(): void
    {
        $slots = $this->calc->freeSlots($this->pro, $this->service, self::WEDNESDAY, CarbonImmutable::parse('2026-12-02 11:30:00', 'UTC'));

        $this->assertSame([], $slots);
    }

    public function test_slots_are_converted_from_the_professional_timezone_to_utc(): void
    {
        // Lagos = UTC+1 : 09:00 locale = 08:00 UTC.
        $this->pro->update(['timezone' => 'Africa/Lagos']);

        $this->assertSame(['08:00', '08:30', '09:00', '09:30', '10:00'], $this->free());
    }

    public function test_weekday_is_computed_in_the_professional_timezone(): void
    {
        // Règle le lundi (0) seulement : 2026-12-07 est un lundi.
        $this->pro->availabilityRules()->delete();
        $this->pro->availabilityRules()->create(['weekday' => 0, 'start_time' => '09:00', 'end_time' => '10:00']);

        $this->assertSame(['09:00'], $this->free(null, '2026-12-07'));
        $this->assertSame([], $this->free(null, '2026-12-08'));
    }
}
