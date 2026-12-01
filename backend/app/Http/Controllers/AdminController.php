<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Professional;
use App\Models\Reminder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Administration minimale (V1) : paiements et remboursements manuels, suspension de comptes. */
class AdminController extends Controller
{
    /** GET /admin/payments?status= : par défaut, les paiements à rembourser. */
    public function payments(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['pending', 'succeeded', 'failed', 'refund_due', 'refunded'])]]);

        $payments = Payment::query()
            ->with(['booking.service:id,name', 'booking.professional:id,name,business_name,phone', 'booking.customer:id,name,phone_whatsapp'])
            ->where('status', $data['status'] ?? Payment::REFUND_DUE)
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (Payment $p) => [
                'id' => $p->id,
                'status' => $p->status,
                'amount_xof' => $p->amount_xof,
                'operator' => $p->operator,
                'provider' => $p->provider,
                'provider_ref' => $p->provider_ref,
                'paid_at' => $p->paid_at?->utc()->format('Y-m-d\TH:i:s\Z'),
                'booking' => [
                    'id' => $p->booking->id,
                    'status' => $p->booking->status,
                    'starts_at' => $p->booking->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    'service' => $p->booking->service->name,
                    'professional' => $p->booking->professional->business_name ?? $p->booking->professional->name,
                    'customer' => ['name' => $p->booking->customer->name, 'phone' => $p->booking->customer->phone_whatsapp],
                ],
            ]);

        return response()->json($payments);
    }

    /** POST /admin/payments/{id}/refunded : l'administrateur a remboursé le client à la main. */
    public function markRefunded(int $id): JsonResponse
    {
        $payment = Payment::findOrFail($id);

        if ($payment->status !== Payment::REFUND_DUE) {
            throw ValidationException::withMessages(['status' => 'Seul un paiement « à rembourser » peut être marqué comme remboursé.']);
        }

        $payment->update([
            'status' => Payment::REFUNDED,
            'raw_payload' => [...($payment->raw_payload ?? []), [
                'received_at' => CarbonImmutable::now()->toIso8601String(),
                'source' => 'admin',
                'status' => Payment::REFUNDED,
                'payload' => ['note' => 'remboursement manuel'],
            ]],
        ]);

        return response()->json(['id' => $payment->id, 'status' => $payment->status]);
    }

    /** GET /admin/reminders?status= : par défaut les messages en échec (échecs de notification à suivre). */
    public function reminders(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['scheduled', 'sent', 'delivered', 'failed', 'cancelled'])]]);

        return response()->json(
            Reminder::with(['booking.service:id,name', 'booking.professional:id,name,business_name', 'booking.customer:id,name,phone_whatsapp'])
                ->where('status', $data['status'] ?? 'failed')
                ->orderByDesc('id')->limit(200)->get()
                ->map(fn (Reminder $r) => [
                    'id' => $r->id, 'channel' => $r->channel, 'kind' => $r->kind, 'status' => $r->status, 'error' => $r->error,
                    'scheduled_at' => $r->scheduled_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    'booking' => [
                        'id' => $r->booking->id, 'service' => $r->booking->service->name,
                        'professional' => $r->booking->professional->business_name ?? $r->booking->professional->name,
                        'customer' => ['name' => $r->booking->customer->name, 'phone' => $r->booking->customer->phone_whatsapp],
                    ],
                ])
        );
    }

    public function professionals(): JsonResponse
    {
        return response()->json(Professional::orderBy('id')->limit(500)->get(['id', 'name', 'business_name', 'slug', 'phone', 'status', 'created_at']));
    }

    /** PATCH /admin/professionals/{id} : suspend ou réactive un compte (la suspension révoque ses jetons). */
    public function updateProfessional(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'suspended'])]]);
        $professional = Professional::findOrFail($id);

        if (in_array($professional->phone, config('auth.admin_phones'), true) && $data['status'] === 'suspended') {
            throw ValidationException::withMessages(['status' => 'Un administrateur ne peut pas être suspendu.']);
        }

        $professional->update(['status' => $data['status']]);
        if ($data['status'] === 'suspended') {
            $professional->tokens()->delete();
        }

        return response()->json($professional->only(['id', 'name', 'slug', 'status']));
    }
}
