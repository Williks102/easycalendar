<?php

namespace Tests\Concerns;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Professional;
use App\Models\Service;
use Carbon\Carbon;
use Tests\Support\RecordingSms;
use Tests\Support\RecordingWhatsApp;

/** Données de test communes : professionnel, service, client, rendez-vous et paiement. */
trait CreatesBookings
{
    protected Professional $pro;

    protected Service $service;

    protected Customer $customer;

    /** Référence : mardi 2026-12-01 08:00 UTC. Appeler dans setUp(). */
    protected function setUpBookings(int $deposit = 3000): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        config(['payments.fake.webhook_secret' => 'test-secret']);

        $this->pro = Professional::create(['phone' => '+2250700000001', 'name' => 'Ama', 'slug' => 'salon-ama', 'business_name' => 'Salon Ama', 'address' => 'Cocody, Abidjan']);
        $this->service = $this->pro->services()->create([
            'name' => 'Coupe', 'duration_min' => 60, 'price_xof' => 10000, 'deposit_xof' => $deposit, 'buffer_min' => 0,
        ]);
        $this->customer = Customer::create(['name' => 'Koné Awa', 'phone_whatsapp' => '+2250700000000']);
        // Ouvert tous les jours de 08:00 à 20:00
        foreach (range(0, 6) as $weekday) {
            $this->pro->availabilityRules()->create(['weekday' => $weekday, 'start_time' => '08:00', 'end_time' => '20:00']);
        }
    }

    /** Remplace les fournisseurs WhatsApp et SMS par des doubles qui gardent les messages. */
    protected function useRecordingMessaging(): void
    {
        RecordingWhatsApp::reset();
        RecordingSms::reset();
        config([
            'messaging.whatsapp.driver' => 'recording', 'messaging.whatsapp.drivers.recording' => RecordingWhatsApp::class,
            'messaging.sms.driver' => 'recording', 'messaging.sms.drivers.recording' => RecordingSms::class,
        ]);
    }

    protected function makeBooking(string $startsAt = '2026-12-02 10:00:00', string $status = Booking::PENDING_PAYMENT, ?string $hold = '2026-12-01 08:10:00'): Booking
    {
        $start = Carbon::parse($startsAt, 'UTC');

        return Booking::create([
            'professional_id' => $this->pro->id, 'service_id' => $this->service->id, 'customer_id' => $this->customer->id,
            'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(60), 'blocked_until' => $start->copy()->addMinutes(60),
            'status' => $status, 'hold_expires_at' => $status === Booking::PENDING_PAYMENT ? $hold : null,
            'cancel_token' => bin2hex(random_bytes(16)),
        ]);
    }

    protected function makePayment(Booking $booking, string $status = Payment::PENDING, ?string $ref = 'fake_ref_1', int $amount = 3000): Payment
    {
        return Payment::create([
            'booking_id' => $booking->id, 'amount_xof' => $amount, 'operator' => 'wave', 'provider' => 'fake',
            'provider_ref' => $ref, 'status' => $status, 'paid_at' => $status === Payment::SUCCEEDED ? now() : null,
        ]);
    }
}
