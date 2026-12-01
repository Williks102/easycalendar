/** Formes des réponses de l'API (docs/API.md). Montants en FCFA entiers, instants en UTC ISO 8601. */

export type PublicService = {
  id: number;
  name: string;
  duration_min: number;
  price_xof: number;
  deposit_xof: number;
};

export type PublicProfile = {
  slug: string;
  name: string;
  business_name: string | null;
  address: string | null;
  timezone: string;
  services: PublicService[];
};

export type SlotsResponse = { date: string; timezone: string; slots: string[] };

export type CreatedBooking = {
  booking_id: number;
  status: "pending_payment";
  starts_at: string;
  ends_at: string;
  hold_expires_at: string;
  service: { id: number; name: string };
  deposit_xof: number;
  payment: { amount_xof: number; checkout_url: string } | null;
};

export type BookingStatus =
  | "pending_payment"
  | "confirmed"
  | "cancelled_by_customer"
  | "cancelled_by_pro"
  | "completed"
  | "no_show"
  | "expired";

export type AgendaBooking = {
  id: number;
  status: BookingStatus;
  starts_at: string;
  ends_at: string;
  service: PublicService;
  customer: { id: number; name: string; phone_whatsapp: string };
};

export type Professional = {
  id: number;
  phone: string;
  name: string;
  slug: string;
  business_name: string | null;
  address: string | null;
  timezone: string;
  status: string;
};

export type Service = PublicService & { buffer_min: number; is_active: boolean };

/** weekday : 0 = lundi ... 6 = dimanche ; heures au format « HH:MM:SS » renvoyé par l'API. */
export type AvailabilityRule = { id?: number; weekday: number; start_time: string; end_time: string };

export type AvailabilityException = {
  id: number;
  date: string;
  type: "closed" | "custom";
  start_time: string | null;
  end_time: string | null;
};

export type AvailabilityResponse = { rules: AvailabilityRule[]; exceptions: AvailabilityException[] };

export type PayoutOperator = "wave" | "orange" | "mtn" | "moov";

export type ProfessionalFull = Professional & {
  whatsapp_number: string | null;
  payout_operator: PayoutOperator | null;
  payout_phone: string | null;
};
