import type { CancellationDeposit } from "./types";
import { formatXof } from "./format";

/** Ce que le client doit savoir avant d'annuler : le sort de l'acompte (docs/SPEC.md, section 4). */
export function cancellationWarning(deposit: CancellationDeposit, amountXof: number, freeHours: number): string {
  switch (deposit) {
    case "refund":
      return `Annulation gratuite : votre acompte de ${formatXof(amountXof)} vous sera remboursé.`;
    case "kept":
      return `À moins de ${freeHours} h du rendez-vous, l'acompte de ${formatXof(amountXof)} reste acquis au professionnel.`;
    case "none":
      return "Aucun acompte n'a été payé : l'annulation est sans frais.";
  }
}

/** Message affiché une fois le rendez-vous annulé, selon ce que l'API a décidé pour l'acompte. */
export function cancelledMessage(deposit: "refund_due" | "deposit_kept" | "no_deposit", amountXof: number): string {
  switch (deposit) {
    case "refund_due":
      return `Votre rendez-vous est annulé. Votre acompte de ${formatXof(amountXof)} vous sera remboursé par le professionnel.`;
    case "deposit_kept":
      return `Votre rendez-vous est annulé. L'acompte de ${formatXof(amountXof)} reste acquis au professionnel.`;
    case "no_deposit":
      return "Votre rendez-vous est annulé.";
  }
}
