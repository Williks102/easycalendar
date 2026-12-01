/**
 * Normalise un numéro saisi à la main en E.164. Les numéros ivoiriens (10 chiffres, avec ou
 * sans 0 initial, avec ou sans +225) deviennent +225XXXXXXXXXX ; un numéro déjà en +… est gardé.
 * Renvoie null si le résultat n'a pas la forme E.164.
 */
export function normalizePhone(input: string): string | null {
  const cleaned = input.replace(/[\s.\-()]/g, "");
  let e164: string;

  if (cleaned.startsWith("+")) e164 = cleaned;
  else if (cleaned.startsWith("00")) e164 = `+${cleaned.slice(2)}`;
  else if (/^\d{10}$/.test(cleaned)) e164 = `+225${cleaned}`;
  else return null;

  return /^\+[1-9]\d{7,14}$/.test(e164) ? e164 : null;
}
