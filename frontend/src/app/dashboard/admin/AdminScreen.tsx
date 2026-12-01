"use client";

import { useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { formatDateTime, formatXof } from "@/lib/format";
import { useApiData } from "../useApiData";
import styles from "../screens.module.css";

type AdminPayment = {
  id: number;
  status: string;
  amount_xof: number;
  operator: string;
  provider_ref: string | null;
  booking: { id: number; status: string; starts_at: string; service: string; professional: string; customer: { name: string; phone: string } };
};

type AdminReminder = {
  id: number;
  channel: "whatsapp" | "sms";
  kind: string;
  status: string;
  error: string | null;
  scheduled_at: string;
  booking: { id: number; service: string; professional: string; customer: { name: string; phone: string } };
};

const KIND_LABELS: Record<string, string> = {
  confirmation: "Confirmation",
  pro_new_booking: "Nouveau rendez-vous (professionnel)",
  reminder_d1: "Rappel J-1",
  reminder_h2: "Rappel H-2",
  cancellation: "Annulation",
  payment_expired: "Paiement expiré",
};

type AdminProfessional = { id: number; name: string; business_name: string | null; slug: string; phone: string; status: "active" | "suspended" };

export default function AdminScreen({ token, onLoggedOut }: { token: string; onLoggedOut: () => void }) {
  const payments = useApiData<AdminPayment[]>("admin/payments", token, onLoggedOut);
  const pros = useApiData<AdminProfessional[]>("admin/professionals", token, onLoggedOut);
  const reminders = useApiData<AdminReminder[]>("admin/reminders", token, onLoggedOut);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState<number | null>(null);

  async function run(id: number, action: () => Promise<unknown>, done: () => void) {
    setBusy(id);
    setNotice(null);
    try {
      await action();
      done();
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : "Erreur inattendue.");
    } finally {
      setBusy(null);
    }
  }

  // 403 : le compte n'est pas administrateur.
  const forbidden = payments.error?.includes("administrateurs");

  return (
    <main className="page">
      <h1>Administration</h1>
      {forbidden && (
        <p role="alert" className="alert">
          Cette page est réservée aux administrateurs de la plateforme.
        </p>
      )}
      {notice && (
        <p role="alert" className="alert">
          {notice}
        </p>
      )}

      {!forbidden && (
        <>
          <section aria-labelledby="refunds-title">
            <h2 id="refunds-title">Paiements à rembourser</h2>
            <p className="muted">Remboursez le client à la main (mobile money), puis marquez le paiement comme remboursé.</p>
            {payments.loading && <p className="muted">Chargement…</p>}
            {payments.error && !forbidden && (
              <div role="alert" className="alert">
                <p>{payments.error}</p>
                <button type="button" className="button buttonSecondary" onClick={payments.reload}>
                  Réessayer
                </button>
              </div>
            )}
            {payments.data && payments.data.length === 0 && <p className="card muted">Aucun remboursement en attente.</p>}
            <ul className={styles.list}>
              {payments.data?.map((p) => (
                <li key={p.id} className="card">
                  <p className={styles.itemTitle}>
                    {formatXof(p.amount_xof)} · {p.operator}
                  </p>
                  <p className={styles.itemMeta}>
                    {p.booking.customer.name} ({p.booking.customer.phone}) · {p.booking.service} chez {p.booking.professional} · rendez-vous du{" "}
                    {formatDateTime(p.booking.starts_at)} ({p.booking.status})
                  </p>
                  <button
                    type="button"
                    className="button"
                    disabled={busy === p.id}
                    onClick={() => {
                      if (!window.confirm(`Confirmer que ${p.booking.customer.name} a été remboursé de ${formatXof(p.amount_xof)} ?`)) return;
                      run(p.id, () => apiFetch(`admin/payments/${p.id}/refunded`, { method: "POST", token }), payments.reload);
                    }}
                  >
                    Marquer comme remboursé
                  </button>
                </li>
              ))}
            </ul>
          </section>

          <section aria-labelledby="failures-title">
            <h2 id="failures-title">Messages en échec</h2>
            <p className="muted">Messages WhatsApp ou SMS que le fournisseur n&apos;a pas pu envoyer.</p>
            {reminders.loading && <p className="muted">Chargement…</p>}
            {reminders.data && reminders.data.length === 0 && <p className="card muted">Aucun message en échec.</p>}
            <ul className={styles.list}>
              {reminders.data?.map((r) => (
                <li key={r.id} className="card">
                  <p className={styles.itemTitle}>
                    {KIND_LABELS[r.kind] ?? r.kind} · {r.channel === "whatsapp" ? "WhatsApp" : "SMS"}
                  </p>
                  <p className={styles.itemMeta}>
                    {r.booking.customer.name} ({r.booking.customer.phone}) · {r.booking.service} chez {r.booking.professional} · prévu le {formatDateTime(r.scheduled_at)}
                  </p>
                  {r.error && <p>Cause : {r.error}</p>}
                </li>
              ))}
            </ul>
          </section>

          <section aria-labelledby="pros-title">
            <h2 id="pros-title">Professionnels</h2>
            {pros.loading && <p className="muted">Chargement…</p>}
            {pros.data && (
              <ul className={styles.list}>
                {pros.data.map((p) => (
                  <li key={p.id} className="card">
                    <p className={styles.itemTitle}>
                      {p.business_name ?? p.name} {p.status === "suspended" && <span className="badge">Suspendu</span>}
                    </p>
                    <p className={styles.itemMeta}>
                      /{p.slug} · {p.phone}
                    </p>
                    <button
                      type="button"
                      className={`button ${p.status === "active" ? "buttonDanger" : "buttonSecondary"}`}
                      disabled={busy === p.id}
                      onClick={() => {
                        const next = p.status === "active" ? "suspended" : "active";
                        if (next === "suspended" && !window.confirm(`Suspendre ${p.business_name ?? p.name} ? Sa page ne sera plus accessible.`)) return;
                        run(p.id, () => apiFetch(`admin/professionals/${p.id}`, { method: "PATCH", body: { status: next }, token }), pros.reload);
                      }}
                    >
                      {p.status === "active" ? "Suspendre" : "Réactiver"}
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </>
      )}
    </main>
  );
}
