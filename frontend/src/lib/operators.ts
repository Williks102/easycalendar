import type { PayoutOperator } from "./types";

/** Opérateurs mobile money pris en charge (docs/PAYMENTS.md). */
export const OPERATORS: { value: PayoutOperator; label: string }[] = [
  { value: "wave", label: "Wave" },
  { value: "orange", label: "Orange Money" },
  { value: "mtn", label: "MTN Mobile Money" },
  { value: "moov", label: "Moov Money" },
];
