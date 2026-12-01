import type { AgendaBooking, BookingStatus } from "./types";
import { dayKey } from "./format";

/** Libellés français des statuts : le statut est toujours écrit, jamais porté par la couleur seule. */
export const STATUS_LABELS: Record<BookingStatus, string> = {
  pending_payment: "En attente de paiement",
  confirmed: "Confirmé",
  cancelled_by_customer: "Annulé par le client",
  cancelled_by_pro: "Annulé par vous",
  completed: "Terminé",
  no_show: "Client absent",
  expired: "Expiré",
};

/** Actions que le professionnel peut faire, avec les statuts de départ (docs/API.md). */
export type AgendaAction = { status: "cancelled_by_pro" | "completed" | "no_show"; label: string };

export function actionsFor(booking: AgendaBooking, now: Date = new Date()): AgendaAction[] {
  const started = new Date(booking.starts_at) <= now;
  if (booking.status === "pending_payment") return [{ status: "cancelled_by_pro", label: "Annuler" }];
  if (booking.status !== "confirmed") return [];

  const actions: AgendaAction[] = [];
  if (started) {
    actions.push({ status: "completed", label: "Terminé" }, { status: "no_show", label: "Client absent" });
  }
  actions.push({ status: "cancelled_by_pro", label: "Annuler" });
  return actions;
}

/** Regroupe les rendez-vous par jour (dans le fuseau du professionnel), jours et rendez-vous triés. */
export function groupByDay(bookings: AgendaBooking[], timeZone: string): { day: string; bookings: AgendaBooking[] }[] {
  const groups = new Map<string, AgendaBooking[]>();
  for (const booking of [...bookings].sort((a, b) => a.starts_at.localeCompare(b.starts_at))) {
    const day = dayKey(booking.starts_at, timeZone);
    groups.set(day, [...(groups.get(day) ?? []), booking]);
  }
  return [...groups.entries()].sort(([a], [b]) => a.localeCompare(b)).map(([day, items]) => ({ day, bookings: items }));
}

/** Numéro E.164 -> lien WhatsApp (wa.me n'accepte que les chiffres). */
export function whatsappLink(phoneE164: string): string {
  return `https://wa.me/${phoneE164.replace(/\D/g, "")}`;
}
