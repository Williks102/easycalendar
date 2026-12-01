/** Secondes restantes avant `deadlineIso` (jamais négatif). */
export function secondsLeft(deadlineIso: string, now: number = Date.now()): number {
  return Math.max(0, Math.ceil((new Date(deadlineIso).getTime() - now) / 1000));
}

/** 125 -> « 2:05 ». */
export function formatCountdown(seconds: number): string {
  const m = Math.floor(seconds / 60);
  const s = seconds % 60;
  return `${m}:${String(s).padStart(2, "0")}`;
}
