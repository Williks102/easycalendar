import type { AvailabilityRule } from "./types";

/** Jours de la semaine dans l'ordre de l'API (0 = lundi ... 6 = dimanche). */
export const WEEKDAYS = ["Lundi", "Mardi", "Mercredi", "Jeudi", "Vendredi", "Samedi", "Dimanche"] as const;

export type Range = { start: string; end: string };

/** « 09:00:00 » (API) -> « 09:00 » (champ heure). */
export function toTimeInput(time: string): string {
  return time.slice(0, 5);
}

/** Règles de l'API -> plages par jour de la semaine, triées. */
export function rulesToWeek(rules: AvailabilityRule[]): Range[][] {
  const week: Range[][] = WEEKDAYS.map(() => []);
  for (const rule of rules) {
    week[rule.weekday]?.push({ start: toTimeInput(rule.start_time), end: toTimeInput(rule.end_time) });
  }
  return week.map((ranges) => ranges.sort((a, b) => a.start.localeCompare(b.start)));
}

/** Plages par jour -> corps de `PUT /availability`. */
export function weekToRules(week: Range[][]): { weekday: number; start_time: string; end_time: string }[] {
  return week.flatMap((ranges, weekday) => ranges.map((r) => ({ weekday, start_time: r.start, end_time: r.end })));
}

/**
 * Contrôle les plages d'un jour comme le fait l'API : heures renseignées, fin après début,
 * pas de chevauchement. Renvoie un message en français, ou null si tout est valide.
 */
export function validateDay(ranges: Range[]): string | null {
  for (const r of ranges) {
    if (!r.start || !r.end) return "Renseignez l'heure de début et de fin de chaque plage.";
    if (r.end <= r.start) return "L'heure de fin doit suivre l'heure de début.";
  }
  const sorted = [...ranges].sort((a, b) => a.start.localeCompare(b.start));
  for (let i = 1; i < sorted.length; i++) {
    if (sorted[i].start < sorted[i - 1].end) return "Les plages d'un même jour ne peuvent pas se chevaucher.";
  }
  return null;
}

/** Copie les plages d'un jour sur d'autres jours (ex. « lundi » -> semaine). */
export function copyDay(week: Range[][], from: number, to: number[]): Range[][] {
  return week.map((ranges, day) => (to.includes(day) ? week[from].map((r) => ({ ...r })) : ranges));
}

/** Texte d'un champ montant -> entier FCFA, ou null si ce n'est pas un entier positif ou nul. */
export function parseAmount(input: string): number | null {
  const digits = input.replace(/[\s  ]/g, "");
  return /^\d{1,9}$/.test(digits) ? Number(digits) : null;
}
