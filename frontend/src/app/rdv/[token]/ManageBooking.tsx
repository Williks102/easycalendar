"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { STATUS_LABELS } from "@/lib/agenda";
import { ApiError, apiFetch } from "@/lib/api";
import { addDays, formatDay, formatTime, formatXof, todayKey } from "@/lib/format";
import { cancelledMessage, cancellationWarning } from "@/lib/policy";
import type { ManagedBooking, SlotsResponse } from "@/lib/types";
import styles from "../../[slug]/booking.module.css";

type Load = { key: number; error: ApiError | null; booking: ManagedBooking | null };

/** Page du lien reçu par message : voir son rendez-vous, l'annuler ou le reporter, sans compte. */
export default function ManageBooking({ token }: { token: string }) {
  const [reload, setReload] = useState(0);
  const [load, setLoad] = useState<Load | null>(null);
  const [panel, setPanel] = useState<"cancel" | "reschedule" | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    apiFetch<ManagedBooking>(`public/bookings/${encodeURIComponent(token)}`, { signal: controller.signal })
      .then((booking) => setLoad({ key: reload, error: null, booking }))
      .catch((e) => {
        if (e instanceof DOMException && e.name === "AbortError") return;
        setLoad({ key: reload, error: e instanceof ApiError ? e : new ApiError(0, "Erreur inattendue."), booking: null });
      });
    return () => controller.abort();
  }, [token, reload]);

  const current = load?.key === reload ? load : null;
  const booking = current?.booking ?? null;

  if (!current) {
    return (
      <main className="page">
        <p className="muted">Chargement de votre rendez-vous…</p>
      </main>
    );
  }

  if (current.error) {
    const invalid = current.error.status === 404;
    return (
      <main className="page">
        <h1>{invalid ? "Lien invalide" : "Page momentanément indisponible"}</h1>
        <p role="alert" className="alert">
          {invalid
            ? "Ce lien ne correspond à aucun rendez-vous. Vérifiez que vous avez ouvert le lien complet reçu par message."
            : current.error.message}
        </p>
        {!invalid && (
          <button type="button" className="button" onClick={() => setReload((n) => n + 1)}>
            Réessayer
          </button>
        )}
      </main>
    );
  }

  if (!booking) return null;

  const tz = booking.professional.timezone;
  const title = booking.professional.business_name ?? booking.professional.name;
  const day = new Intl.DateTimeFormat("en-CA", { timeZone: tz, year: "numeric", month: "2-digit", day: "2-digit" }).format(new Date(booking.starts_at));

  async function cancel() {
    setBusy(true);
    setError(null);
    try {
      const result = await apiFetch<{ status: string; deposit: "refund_due" | "deposit_kept" | "no_deposit" }>(`public/bookings/${token}/cancel`, { method: "POST" });
      setNotice(cancelledMessage(result.deposit, booking!.deposit_xof));
      setPanel(null);
      setReload((n) => n + 1);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "Erreur inattendue.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="page">
      <h1>Mon rendez-vous</h1>

      {notice && (
        <p role="status" className="alert alertSuccess">
          {notice}
        </p>
      )}

      <section className="card" aria-labelledby="booking-title">
        <h2 id="booking-title">
          {booking.service.name} chez {title}
        </h2>
        <p>
          <strong>
            {formatDay(day)} à {formatTime(booking.starts_at, tz)}
          </strong>{" "}
          <span className="badge">{STATUS_LABELS[booking.status]}</span>
        </p>
        {booking.professional.address && <p className="muted">{booking.professional.address}</p>}
        {booking.deposit_xof > 0 && (
          <p className="muted">
            Acompte : {formatXof(booking.deposit_xof)}
            {booking.payment_status === "succeeded" && " (payé)"}
            {booking.payment_status === "refund_due" && " (remboursement en cours)"}
            {booking.payment_status === "refunded" && " (remboursé)"}
          </p>
        )}
      </section>

      {error && (
        <p role="alert" className="alert">
          {error}
        </p>
      )}

      {booking.status === "pending_payment" && (
        <p className="alert alertSuccess">Ce rendez-vous attend encore le paiement de l&apos;acompte pour être confirmé.</p>
      )}

      {booking.can_cancel && panel !== "cancel" && panel !== "reschedule" && (
        <div style={{ display: "grid", gap: "0.5rem" }}>
          {booking.can_reschedule && (
            <button type="button" className="button buttonSecondary buttonBlock" onClick={() => { setPanel("reschedule"); setNotice(null); }}>
              Reporter le rendez-vous
            </button>
          )}
          <button type="button" className="button buttonDanger buttonBlock" onClick={() => { setPanel("cancel"); setNotice(null); }}>
            Annuler le rendez-vous
          </button>
          {booking.status === "confirmed" && !booking.can_reschedule && (
            <p className="muted">Le report n&apos;est plus possible à moins de {booking.free_cancellation_hours} h du rendez-vous.</p>
          )}
        </div>
      )}

      {panel === "cancel" && (
        <section className="card" aria-labelledby="cancel-title">
          <h2 id="cancel-title">Annuler ce rendez-vous ?</h2>
          <p role="note">{cancellationWarning(booking.cancellation_deposit, booking.deposit_xof, booking.free_cancellation_hours)}</p>
          <div style={{ display: "grid", gap: "0.5rem" }}>
            <button type="button" className="button buttonDanger buttonBlock" disabled={busy} onClick={cancel}>
              {busy ? "Annulation…" : "Oui, annuler le rendez-vous"}
            </button>
            <button type="button" className="button buttonSecondary buttonBlock" onClick={() => setPanel(null)}>
              Garder mon rendez-vous
            </button>
          </div>
        </section>
      )}

      {panel === "reschedule" && (
        <Reschedule
          token={token}
          booking={booking}
          timeZone={tz}
          onCancel={() => setPanel(null)}
          onDone={() => {
            setPanel(null);
            setNotice("Votre rendez-vous est déplacé. Votre acompte est reporté sur le nouveau créneau, et vous recevez une nouvelle confirmation.");
            setReload((n) => n + 1);
          }}
        />
      )}

      {!booking.can_cancel && booking.status !== "pending_payment" && (
        <p>
          <Link href={`/${booking.professional.slug}`} className="button buttonSecondary">
            Réserver un nouveau rendez-vous
          </Link>
        </p>
      )}
    </main>
  );
}

type SlotsResult = { key: string; error: string | null; slots: string[] };

function Reschedule({ token, booking, timeZone, onCancel, onDone }: { token: string; booking: ManagedBooking; timeZone: string; onCancel: () => void; onDone: () => void }) {
  const today = todayKey(timeZone);
  const [date, setDate] = useState(today);
  const [result, setResult] = useState<SlotsResult | null>(null);
  const [slot, setSlot] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [attempt, setAttempt] = useState(0);

  const key = `${date}|${attempt}`;
  const state = result?.key !== key ? ({ status: "loading" } as const) : result.error ? ({ status: "error", message: result.error } as const) : ({ status: "ready", slots: result.slots } as const);

  useEffect(() => {
    const controller = new AbortController();
    apiFetch<SlotsResponse>(`public/bookings/${token}/slots?date=${date}`, { signal: controller.signal })
      .then((data) => setResult({ key, error: null, slots: data.slots }))
      .catch((e) => {
        if (e instanceof DOMException && e.name === "AbortError") return;
        setResult({ key, error: e instanceof ApiError ? e.message : "Erreur inattendue.", slots: [] });
      });
    return () => controller.abort();
  }, [token, date, key]);

  async function confirm() {
    if (!slot) return;
    setBusy(true);
    setError(null);
    try {
      await apiFetch(`public/bookings/${token}/reschedule`, { method: "POST", body: { starts_at: slot } });
      onDone();
    } catch (e) {
      if (e instanceof ApiError && e.status === 409) {
        setError(e.message.includes("pris") ? "Ce créneau vient d'être pris. Choisissez-en un autre." : e.message);
        setSlot(null);
        setAttempt((n) => n + 1);
      } else {
        setError(e instanceof ApiError ? e.message : "Erreur inattendue.");
      }
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="card" aria-labelledby="resched-title">
      <h2 id="resched-title">Choisir un nouveau créneau</h2>
      <p className="muted">Votre acompte de {formatXof(booking.deposit_xof)} est reporté sur le nouveau créneau.</p>
      {error && (
        <p role="alert" className="alert">
          {error}
        </p>
      )}
      <label className="field">
        <span className="label">Jour</span>
        <input className="input" type="date" value={date} min={today} max={addDays(today, 90)} onChange={(e) => { if (e.target.value) { setDate(e.target.value); setSlot(null); } }} />
      </label>
      {state.status === "loading" && <p className="muted">Chargement des créneaux…</p>}
      {state.status === "error" && (
        <div role="alert" className="alert">
          <p>{state.message}</p>
          <button type="button" className="button buttonSecondary" onClick={() => setAttempt((n) => n + 1)}>
            Réessayer
          </button>
        </div>
      )}
      {state.status === "ready" && state.slots.length === 0 && <p className="muted">Aucun créneau libre ce jour-là. Essayez un autre jour.</p>}
      {state.status === "ready" && state.slots.length > 0 && (
        <ul className={styles.slots} aria-label="Créneaux libres">
          {state.slots.map((s) => (
            <li key={s}>
              <button type="button" className={styles.slot} aria-pressed={slot === s} onClick={() => setSlot(s)}>
                {formatTime(s, timeZone)}
              </button>
            </li>
          ))}
        </ul>
      )}
      <div style={{ display: "grid", gap: "0.5rem", marginTop: "1rem" }}>
        <button type="button" className="button buttonBlock" disabled={!slot || busy} onClick={confirm}>
          {busy ? "Report…" : "Confirmer le nouveau créneau"}
        </button>
        <button type="button" className="button buttonSecondary buttonBlock" onClick={onCancel}>
          Garder l&apos;horaire actuel
        </button>
      </div>
    </section>
  );
}
