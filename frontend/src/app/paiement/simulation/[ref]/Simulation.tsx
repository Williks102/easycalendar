"use client";

import { useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";

/**
 * Page de paiement simulée (fournisseur « fake », développement seulement) : tient la place de la
 * page de l'agrégateur. Hors fournisseur factice, l'API n'expose pas cette simulation.
 */
export default function Simulation({ reference }: { reference: string }) {
  const [result, setResult] = useState<{ ok: boolean; message: string } | null>(null);
  const [busy, setBusy] = useState(false);

  async function simulate(status: "succeeded" | "failed") {
    setBusy(true);
    try {
      await apiFetch(`dev/fake-payments/${encodeURIComponent(reference)}`, { method: "POST", body: { status } });
      setResult({ ok: true, message: status === "succeeded" ? "Paiement validé. Vous pouvez fermer cet onglet." : "Paiement refusé. Vous pouvez fermer cet onglet." });
    } catch (e) {
      setResult({ ok: false, message: e instanceof ApiError && e.status === 404 ? "Simulation indisponible : ce n'est pas un environnement de développement." : e instanceof ApiError ? e.message : "Erreur inattendue." });
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="page">
      <h1>Paiement simulé</h1>
      <p className="alert alertSuccess">Environnement de développement : aucun argent ne bouge.</p>
      <p className="muted">Référence : {reference}</p>
      {result && (
        <p role={result.ok ? "status" : "alert"} className={result.ok ? "alert alertSuccess" : "alert"}>
          {result.message}
        </p>
      )}
      <div style={{ display: "grid", gap: "0.5rem" }}>
        <button type="button" className="button buttonBlock" disabled={busy} onClick={() => simulate("succeeded")}>
          Valider le paiement
        </button>
        <button type="button" className="button buttonSecondary buttonBlock" disabled={busy} onClick={() => simulate("failed")}>
          Refuser le paiement
        </button>
      </div>
    </main>
  );
}
