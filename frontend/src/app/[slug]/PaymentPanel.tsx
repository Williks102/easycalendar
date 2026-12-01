"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { formatCountdown, secondsLeft } from "@/lib/countdown";
import { formatDay, formatTime, formatXof } from "@/lib/format";
import { OPERATORS } from "@/lib/operators";
import type { BookingView, CreatedBooking, PaymentInstructions, PayoutOperator } from "@/lib/types";
import styles from "./booking.module.css";

const POLL_MS = 3000;

/**
 * Après la réservation : paiement de l'acompte, suivi de son état (le serveur confirme par
 * webhook), nouvel essai en cas d'échec, libération du créneau à l'expiration de la retenue.
 */
export default function PaymentPanel({ created, title, day, timeZone }: { created: CreatedBooking; title: string; day: string; timeZone: string }) {
  const [view, setView] = useState<BookingView | null>(null);
  const [payment, setPayment] = useState<PaymentInstructions | null>(created.payment);
  const [now, setNow] = useState(() => Date.now());
  const [operator, setOperator] = useState<PayoutOperator | "">("");
  const [retryError, setRetryError] = useState<string | null>(null);
  const [retrying, setRetrying] = useState(false);

  const status = view?.status ?? created.status;
  const waiting = status === "pending_payment";

  // Suivi du rendez-vous tant qu'il attend le paiement.
  useEffect(() => {
    if (!waiting) return;
    let cancelled = false;
    const tick = () =>
      apiFetch<BookingView>(`public/bookings/${created.token}`)
        .then((data) => !cancelled && setView(data))
        .catch(() => {
          /* réseau instable : le prochain passage réessaie */
        });
    tick();
    const id = setInterval(tick, POLL_MS);
    return () => {
      cancelled = true;
      clearInterval(id);
    };
  }, [waiting, created.token]);

  // Compte à rebours de la retenue.
  useEffect(() => {
    if (!waiting) return;
    const id = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(id);
  }, [waiting]);

  async function retry() {
    if (!operator) return setRetryError("Choisissez un opérateur.");
    setRetrying(true);
    setRetryError(null);
    try {
      setPayment(await apiFetch<PaymentInstructions>(`public/bookings/${created.token}/payments`, { method: "POST", body: { operator } }));
      setView((v) => (v ? { ...v, payment_status: "pending" } : v));
    } catch (e) {
      setRetryError(e instanceof ApiError ? e.message : "Erreur inattendue.");
    } finally {
      setRetrying(false);
    }
  }

  const when = `${formatDay(day)} à ${formatTime(created.starts_at, timeZone)}`;
  const holdLeft = created.hold_expires_at ? secondsLeft(view?.hold_expires_at ?? created.hold_expires_at, now) : 0;

  if (status === "confirmed") {
    return (
      <main className="page">
        <h1>Rendez-vous confirmé</h1>
        <div className="card" role="status">
          <p>
            <strong>{created.service.name}</strong> chez {title}
          </p>
          <p>{when}</p>
          {created.deposit_xof > 0 && <p>Acompte de {formatXof(created.deposit_xof)} reçu. Merci !</p>}
          <p className="muted">Vous allez recevoir la confirmation et les rappels sur WhatsApp.</p>
          <p>
            <Link href={`/rdv/${created.token}`} className="button buttonSecondary">
              Gérer mon rendez-vous
            </Link>
          </p>
          <p className="muted">Gardez ce lien (il est aussi dans le message de confirmation) pour annuler ou reporter.</p>
        </div>
      </main>
    );
  }

  if (status !== "pending_payment") {
    return (
      <main className="page">
        <h1>Créneau libéré</h1>
        <p role="alert" className="alert">
          Le paiement n&apos;a pas été reçu à temps : le créneau est de nouveau disponible pour d&apos;autres clients.
        </p>
        <button type="button" className="button" onClick={() => window.location.reload()}>
          Choisir un autre créneau
        </button>
      </main>
    );
  }

  const failed = view?.payment_status === "failed";

  return (
    <main className="page">
      <h1>Payez l&apos;acompte pour confirmer</h1>
      <div className="card">
        <p>
          <strong>{created.service.name}</strong> chez {title}
        </p>
        <p>{when}</p>
        <p>
          Acompte à payer : <strong>{formatXof(created.deposit_xof)}</strong>
        </p>
        <p className={styles.countdown} role="timer" aria-live="off">
          {holdLeft > 0 ? `Créneau retenu encore ${formatCountdown(holdLeft)}` : "Délai dépassé : vérification en cours…"}
        </p>
      </div>

      {failed ? (
        <div className="card">
          <p role="alert" className="alert">
            Le paiement a échoué ou a été refusé. Vous pouvez réessayer tant que le créneau est retenu.
          </p>
          <fieldset className="field" style={{ border: 0, padding: 0 }}>
            <legend className="label">Payer avec</legend>
            <div className={styles.operators}>
              {OPERATORS.map((o) => (
                <label key={o.value} className={styles.operator}>
                  <input type="radio" name="retry-operator" checked={operator === o.value} onChange={() => setOperator(o.value)} />
                  {o.label}
                </label>
              ))}
            </div>
          </fieldset>
          {retryError && (
            <p role="alert" className="alert">
              {retryError}
            </p>
          )}
          <button type="button" className="button buttonBlock" onClick={retry} disabled={retrying}>
            {retrying ? "Envoi…" : "Réessayer le paiement"}
          </button>
        </div>
      ) : (
        <div className="card">
          {payment?.instructions && <p>{payment.instructions}</p>}
          {payment?.checkout_url && (
            <a className="button buttonBlock" href={payment.checkout_url} target="_blank" rel="noopener noreferrer">
              Payer {formatXof(created.deposit_xof)}
            </a>
          )}
          <p className="muted" role="status">
            En attente de votre paiement… Cette page se met à jour toute seule dès qu&apos;il est reçu.
          </p>
        </div>
      )}
    </main>
  );
}
