/** Fuseau d'affichage par défaut : les dates sont stockées en UTC, affichées à Abidjan (CLAUDE.md). */
export const DISPLAY_TIMEZONE = "Africa/Abidjan";

/** Montant en FCFA : toujours un entier, jamais de décimales (ex. 10000 -> « 10 000 FCFA »). */
export function formatXof(amount: number): string {
  if (!Number.isInteger(amount)) {
    throw new RangeError("Un montant en FCFA doit être un entier.");
  }
  const digits = new Intl.NumberFormat("fr-FR", { maximumFractionDigits: 0 }).format(amount);
  // Espace insécable fine (U+202F) -> espace insécable ordinaire, plus sûre à l'affichage.
  return `${digits.replace(/ /g, " ")} FCFA`;
}

/** Date et heure d'un instant UTC (ISO 8601) affichées à Abidjan (ex. « 2 décembre 2026 à 09:30 »). */
export function formatDateTime(isoUtc: string, timeZone: string = DISPLAY_TIMEZONE): string {
  return new Intl.DateTimeFormat("fr-FR", { timeZone, dateStyle: "long", timeStyle: "short" }).format(new Date(isoUtc));
}

/** Heure d'un instant UTC dans le fuseau du professionnel (ex. « 09:30 »). */
export function formatTime(isoUtc: string, timeZone: string = DISPLAY_TIMEZONE): string {
  return new Intl.DateTimeFormat("fr-FR", { timeZone, hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).format(
    new Date(isoUtc),
  );
}

/** Jour (Y-m-d) d'un instant UTC dans le fuseau donné. */
export function dayKey(isoUtc: string, timeZone: string = DISPLAY_TIMEZONE): string {
  return new Intl.DateTimeFormat("en-CA", { timeZone, year: "numeric", month: "2-digit", day: "2-digit" }).format(
    new Date(isoUtc),
  );
}

/** Aujourd'hui (Y-m-d) dans le fuseau donné. */
export function todayKey(timeZone: string = DISPLAY_TIMEZONE, now: Date = new Date()): string {
  return dayKey(now.toISOString(), timeZone);
}

/** Ajoute des jours à un jour Y-m-d (calcul en UTC : pas d'effet de l'heure d'été). */
export function addDays(day: string, days: number): string {
  const date = new Date(`${day}T00:00:00Z`);
  date.setUTCDate(date.getUTCDate() + days);
  return date.toISOString().slice(0, 10);
}

/** Libellé d'un jour Y-m-d (ex. « mercredi 2 décembre »). */
export function formatDay(day: string): string {
  return new Intl.DateTimeFormat("fr-FR", { timeZone: "UTC", weekday: "long", day: "numeric", month: "long" }).format(
    new Date(`${day}T00:00:00Z`),
  );
}

/** Lundi de la semaine contenant le jour Y-m-d (les semaines commencent le lundi). */
export function startOfWeek(day: string): string {
  const weekday = new Date(`${day}T00:00:00Z`).getUTCDay(); // 0 = dimanche
  return addDays(day, -((weekday + 6) % 7));
}
