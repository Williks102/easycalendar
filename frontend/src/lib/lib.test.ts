import { describe, expect, it } from "vitest";
import { actionsFor, groupByDay, whatsappLink } from "./agenda";
import { ApiError } from "./api";
import { addDays, dayKey, formatDay, formatTime, startOfWeek, todayKey } from "./format";
import { normalizePhone } from "./phone";
import type { AgendaBooking } from "./types";

const booking = (over: Partial<AgendaBooking>): AgendaBooking => ({
  id: 1,
  status: "confirmed",
  starts_at: "2026-12-02T09:30:00Z",
  ends_at: "2026-12-02T10:30:00Z",
  service: { id: 1, name: "Coupe", duration_min: 60, price_xof: 10000, deposit_xof: 3000 },
  customer: { id: 1, name: "Koné Awa", phone_whatsapp: "+2250700000000" },
  ...over,
});

describe("normalizePhone", () => {
  it("convertit les numéros ivoiriens en E.164", () => {
    expect(normalizePhone("07 00 00 00 00")).toBe("+225" + "0700000000");
    expect(normalizePhone("0700000000")).toBe("+2250700000000");
    expect(normalizePhone("+225 07 00 00 00 00")).toBe("+2250700000000");
    expect(normalizePhone("00225 0700000000")).toBe("+2250700000000");
  });

  it("refuse ce qui n'est pas un numéro", () => {
    expect(normalizePhone("abc")).toBeNull();
    expect(normalizePhone("123")).toBeNull();
    expect(normalizePhone("")).toBeNull();
  });
});

describe("dates", () => {
  it("affiche l'heure dans le fuseau du professionnel", () => {
    expect(formatTime("2026-12-02T09:30:00Z", "Africa/Abidjan")).toBe("09:30");
    expect(formatTime("2026-12-02T09:30:00Z", "Africa/Lagos")).toBe("10:30");
  });

  it("calcule le jour dans le fuseau, pas en UTC", () => {
    expect(dayKey("2026-12-01T23:30:00Z", "Africa/Lagos")).toBe("2026-12-02");
    expect(dayKey("2026-12-01T23:30:00Z", "Africa/Abidjan")).toBe("2026-12-01");
    expect(todayKey("Africa/Lagos", new Date("2026-12-01T23:30:00Z"))).toBe("2026-12-02");
  });

  it("ajoute des jours en passant les fins de mois et d'année", () => {
    expect(addDays("2026-12-31", 1)).toBe("2027-01-01");
    expect(addDays("2026-03-01", -1)).toBe("2026-02-28");
  });

  it("commence la semaine le lundi", () => {
    expect(startOfWeek("2026-12-02")).toBe("2026-11-30"); // mercredi -> lundi
    expect(startOfWeek("2026-11-30")).toBe("2026-11-30"); // lundi
    expect(startOfWeek("2026-12-06")).toBe("2026-11-30"); // dimanche -> lundi précédent
  });

  it("écrit le jour en français", () => {
    expect(formatDay("2026-12-02")).toBe("mercredi 2 décembre");
  });
});

describe("agenda", () => {
  it("regroupe par jour local et trie", () => {
    const groups = groupByDay(
      [
        booking({ id: 3, starts_at: "2026-12-03T09:00:00Z" }),
        booking({ id: 2, starts_at: "2026-12-02T14:00:00Z" }),
        booking({ id: 1, starts_at: "2026-12-02T09:00:00Z" }),
      ],
      "Africa/Abidjan",
    );
    expect(groups.map((g) => g.day)).toEqual(["2026-12-02", "2026-12-03"]);
    expect(groups[0].bookings.map((b) => b.id)).toEqual([1, 2]);
  });

  it("propose les actions selon le statut et l'heure (docs/API.md)", () => {
    const before = new Date("2026-12-02T08:00:00Z");
    const after = new Date("2026-12-02T11:00:00Z");

    expect(actionsFor(booking({}), before).map((a) => a.status)).toEqual(["cancelled_by_pro"]);
    expect(actionsFor(booking({}), after).map((a) => a.status)).toEqual(["completed", "no_show", "cancelled_by_pro"]);
    expect(actionsFor(booking({ status: "pending_payment" }), after).map((a) => a.status)).toEqual(["cancelled_by_pro"]);
    for (const status of ["completed", "no_show", "expired", "cancelled_by_pro", "cancelled_by_customer"] as const) {
      expect(actionsFor(booking({ status }), after)).toEqual([]);
    }
  });

  it("construit le lien WhatsApp avec les seuls chiffres", () => {
    expect(whatsappLink("+2250700000000")).toBe("https://wa.me/2250700000000");
  });
});

describe("ApiError", () => {
  it("garde le statut et les erreurs par champ", () => {
    const error = new ApiError(422, "Invalide", { phone: ["Format invalide"] });
    expect(error.status).toBe(422);
    expect(error.fieldErrors.phone).toEqual(["Format invalide"]);
  });
});

import { copyDay, parseAmount, rulesToWeek, toTimeInput, validateDay, weekToRules } from "./hours";

describe("hours", () => {
  it("convertit les règles de l'API en semaine et inversement", () => {
    const week = rulesToWeek([
      { weekday: 2, start_time: "14:00:00", end_time: "18:00:00" },
      { weekday: 2, start_time: "09:00:00", end_time: "12:00:00" },
      { weekday: 6, start_time: "10:00:00", end_time: "13:00:00" },
    ]);
    expect(week[2]).toEqual([
      { start: "09:00", end: "12:00" },
      { start: "14:00", end: "18:00" },
    ]);
    expect(week[0]).toEqual([]);
    expect(weekToRules(week)).toEqual([
      { weekday: 2, start_time: "09:00", end_time: "12:00" },
      { weekday: 2, start_time: "14:00", end_time: "18:00" },
      { weekday: 6, start_time: "10:00", end_time: "13:00" },
    ]);
    expect(toTimeInput("09:00:00")).toBe("09:00");
  });

  it("valide les plages d'un jour comme l'API", () => {
    expect(validateDay([])).toBeNull();
    expect(validateDay([{ start: "09:00", end: "12:00" }, { start: "12:00", end: "15:00" }])).toBeNull();
    expect(validateDay([{ start: "09:00", end: "" }])).toMatch(/Renseignez/);
    expect(validateDay([{ start: "12:00", end: "09:00" }])).toMatch(/fin doit suivre/);
    expect(validateDay([{ start: "12:00", end: "12:00" }])).toMatch(/fin doit suivre/);
    expect(validateDay([{ start: "09:00", end: "12:00" }, { start: "11:00", end: "14:00" }])).toMatch(/chevaucher/);
  });

  it("copie un jour sur d'autres jours sans partager les objets", () => {
    const week = rulesToWeek([{ weekday: 0, start_time: "09:00:00", end_time: "17:00:00" }]);
    const copied = copyDay(week, 0, [1, 2]);
    expect(copied[1]).toEqual([{ start: "09:00", end: "17:00" }]);
    expect(copied[3]).toEqual([]);
    copied[1][0].start = "10:00";
    expect(copied[0][0].start).toBe("09:00");
    expect(copied[2][0].start).toBe("09:00");
  });

  it("lit un montant en FCFA entier", () => {
    expect(parseAmount("10000")).toBe(10000);
    expect(parseAmount("10 000")).toBe(10000);
    expect(parseAmount("0")).toBe(0);
    expect(parseAmount("10,5")).toBeNull();
    expect(parseAmount("-5")).toBeNull();
    expect(parseAmount("")).toBeNull();
    expect(parseAmount("abc")).toBeNull();
  });
});

import { formatCountdown, secondsLeft } from "./countdown";

describe("countdown", () => {
  it("compte les secondes restantes sans jamais être négatif", () => {
    const now = Date.parse("2026-12-01T08:00:00Z");
    expect(secondsLeft("2026-12-01T08:10:00Z", now)).toBe(600);
    expect(secondsLeft("2026-12-01T08:00:00.400Z", now)).toBe(1);
    expect(secondsLeft("2026-12-01T07:59:00Z", now)).toBe(0);
  });

  it("formate en minutes:secondes", () => {
    expect(formatCountdown(125)).toBe("2:05");
    expect(formatCountdown(600)).toBe("10:00");
    expect(formatCountdown(0)).toBe("0:00");
  });
});

import { cancelledMessage, cancellationWarning } from "./policy";

describe("politique d'annulation", () => {
  it("annonce le sort de l'acompte avant l'annulation", () => {
    expect(cancellationWarning("refund", 3000, 24)).toBe("Annulation gratuite : votre acompte de 3 000 FCFA vous sera remboursé.");
    expect(cancellationWarning("kept", 3000, 24)).toContain("À moins de 24 h du rendez-vous");
    expect(cancellationWarning("kept", 3000, 24)).toContain("reste acquis au professionnel");
    expect(cancellationWarning("none", 0, 24)).toContain("sans frais");
  });

  it("confirme le sort de l'acompte après l'annulation", () => {
    expect(cancelledMessage("refund_due", 3000)).toContain("vous sera remboursé");
    expect(cancelledMessage("deposit_kept", 3000)).toContain("reste acquis");
    expect(cancelledMessage("no_deposit", 0)).toBe("Votre rendez-vous est annulé.");
  });
});
