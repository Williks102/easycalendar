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

export type PayoutOperator = "wave" | "orange" | "mtn" | "moov";

export type PaymentInstructions = { amount_xof: number; checkout_url: string | null; instructions: string | null };

export type CreatedBooking = {
  booking_id: number;
  /** Jeton du rendez-vous : suivi du paiement, annulation et report (lien reçu aussi par message). */
  token: string;
  status: "pending_payment" | "confirmed";
  starts_at: string;
  ends_at: string;
  /** null quand il n'y a pas d'acompte : le rendez-vous est confirmé tout de suite. */
  hold_expires_at: string | null;
  service: { id: number; name: string };
  deposit_xof: number;
  payment: PaymentInstructions | null;
};

/** Rendez-vous lu par son jeton (GET /public/bookings/{token}). */
export type CancellationDeposit = "refund" | "kept" | "none";

export type BookingView = {
  status: BookingStatus;
  starts_at: string;
  ends_at: string;
  hold_expires_at: string | null;
  customer_name: string;
  deposit_xof: number;
  payment_status: "pending" | "succeeded" | "failed" | "refund_due" | "refunded" | null;
  service: { id: number; name: string; duration_min: number; price_xof: number };
  professional: { slug: string; name: string; business_name: string | null; address: string | null; timezone: string };
};

/** Rendez-vous du lien reçu par message : ajoute ce que le client peut faire (GET /public/bookings/{token}). */
export type ManagedBooking = BookingView & {
  can_cancel: boolean;
  can_reschedule: boolean;
  free_cancellation_hours: number;
  cancellation_deposit: CancellationDeposit;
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
  is_admin?: boolean;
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

export type ProfessionalFull = Professional & {
  whatsapp_number: string | null;
  payout_operator: PayoutOperator | null;
  payout_phone: string | null;
};
