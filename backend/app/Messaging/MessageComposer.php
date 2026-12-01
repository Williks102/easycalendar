<?php

namespace App\Messaging;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\Reminder;
use Carbon\CarbonImmutable;

/**
 * Compose les messages de docs/NOTIFICATIONS.md. Les textes sont ceux des modèles WhatsApp
 * à faire approuver : les modifier ici impose de redéposer le modèle chez le fournisseur.
 */
class MessageComposer
{
    /** Clé de reminders.kind -> [nom du modèle WhatsApp, texte avec variables {{n}}]. */
    private const TEMPLATES = [
        'confirmation' => ['booking_confirmation', 'Bonjour {{1}}, votre rendez-vous chez {{2}} est confirmé : {{3}}, le {{4}} à {{5}}. Adresse : {{6}}. Pour annuler ou reporter : {{7}}'],
        'reminder_d1' => ['reminder_d1', 'Rappel : vous avez rendez-vous demain chez {{1}} à {{2}} ({{3}}). Pour annuler ou reporter : {{4}}'],
        'reminder_h2' => ['reminder_h2', 'Rappel : votre rendez-vous chez {{1}} est dans 2 heures, à {{2}}. Adresse : {{3}}'],
        'pro_new_booking' => ['pro_new_booking', 'Nouveau rendez-vous : {{1}}, {{2}}, le {{3}} à {{4}}. Acompte payé : {{5}} FCFA.'],
        'cancellation' => ['booking_cancelled', 'Le rendez-vous du {{1}} à {{2}} chez {{3}} a été annulé. {{4}}'],
        'payment_expired' => ['payment_expired', "Votre créneau chez {{1}} n'a pas été confirmé faute de paiement. Pour réserver à nouveau : {{2}}"],
    ];

    public static function templateName(string $kind): string
    {
        return self::TEMPLATES[$kind][0];
    }

    public function compose(Reminder $reminder): Message
    {
        $booking = $reminder->booking()->with(['service', 'professional', 'customer', 'payments'])->firstOrFail();
        $pro = $booking->professional;
        $business = $pro->business_name ?? $pro->name;
        $start = CarbonImmutable::instance($booking->starts_at)->setTimezone($pro->timezone)->locale('fr');
        $date = $start->translatedFormat('l j F Y');
        $time = $start->format('H:i');
        $address = $pro->address ?: 'non précisée';
        $link = rtrim(config('app.frontend_url'), '/').'/rdv/'.$booking->cancel_token;

        [$to, $params] = match ($reminder->kind) {
            'confirmation' => [$booking->customer->phone_whatsapp, [$booking->customer->name, $business, $booking->service->name, $date, $time, $address, $link]],
            'reminder_d1' => [$booking->customer->phone_whatsapp, [$business, $time, $booking->service->name, $link]],
            'reminder_h2' => [$booking->customer->phone_whatsapp, [$business, $time, $address]],
            'pro_new_booking' => [$this->proPhone($booking), [$booking->customer->name, $booking->service->name, $date, $time, (string) $this->paidAmount($booking)]],
            'cancellation' => $this->cancellation($booking, $date, $time, $business),
            'payment_expired' => [$booking->customer->phone_whatsapp, [$business, rtrim(config('app.frontend_url'), '/').'/'.$pro->slug]],
        };

        [$template, $pattern] = self::TEMPLATES[$reminder->kind];

        return new Message($to, $template, $params, $this->fill($pattern, $params));
    }

    /** Annulation : le message va à l'autre partie, avec le sort de l'acompte. */
    private function cancellation(Booking $booking, string $date, string $time, string $business): array
    {
        $byCustomer = $booking->status === Booking::CANCELLED_BY_CUSTOMER;
        $deposit = $booking->payments->first(fn (Payment $p) => in_array($p->status, [Payment::SUCCEEDED, Payment::REFUND_DUE, Payment::REFUNDED], true));

        $policy = match (true) {
            $deposit === null => '',
            in_array($deposit->status, [Payment::REFUND_DUE, Payment::REFUNDED], true) => $byCustomer ? "L'acompte est remboursé au client." : 'Votre acompte vous sera remboursé.',
            default => $byCustomer ? "Vous conservez l'acompte." : "L'acompte reste acquis au professionnel.",
        };

        $to = $byCustomer ? $this->proPhone($booking) : $booking->customer->phone_whatsapp;

        return [$to, [$date, $time, $business, $policy]];
    }

    private function proPhone(Booking $booking): string
    {
        return $booking->professional->whatsapp_number ?: $booking->professional->phone;
    }

    private function paidAmount(Booking $booking): int
    {
        return (int) $booking->payments->where('status', Payment::SUCCEEDED)->sum('amount_xof');
    }

    /** @param  list<string>  $params */
    private function fill(string $pattern, array $params): string
    {
        $text = preg_replace_callback('/\{\{(\d+)\}\}/', fn ($m) => $params[(int) $m[1] - 1] ?? '', $pattern);

        return trim(preg_replace('/\s{2,}/', ' ', $text));
    }
}
