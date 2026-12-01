"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { STATUS_LABELS, actionsFor, groupByDay, whatsappLink, type AgendaAction } from "@/lib/agenda";
import { ApiError, apiFetch } from "@/lib/api";
import { addDays, formatDay, formatTime, formatXof, startOfWeek, todayKey } from "@/lib/format";
import type { AgendaBooking, Professional } from "@/lib/types";
import ShareLink from "./ShareLink";
import styles from "./agenda.module.css";

type View = "day" | "week" | "list";
type Load = { status: "loading" } | { status: "error"; message: string } | { status: "ready"; bookings: AgendaBooking[] };
type AgendaResult = { key: string; error: string | null; bookings: AgendaBooking[] };

const VIEWS: { id: View; label: string }[] = [
  { id: "day", label: "Jour" },
  { id: "week", label: "Semaine" },
  { id: "list", label: "Liste" },
];

export default function Agenda({ token, onLoggedOut }: { token: string; onLoggedOut: () => void }) {
  const [pro, setPro] = useState<Professional | null>(null);
  const [view, setView] = useState<View>("week");
  const [anchor, setAnchor] = useState<string | null>(null);
  const [result, setResult] = useState<AgendaResult | null>(null);
  const [profileError, setProfileError] = useState<string | null>(null);
  const [reload, setReload] = useState(0);
  const [actionError, setActionError] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);

  const tz = pro?.timezone ?? "Africa/Abidjan";

  // Session expirée ou révoquée : retour à la connexion.
  const handleError = useCallback(
    (error: unknown): string => {
      if (error instanceof ApiError && error.status === 401) {
        onLoggedOut();
        return "Session expirée.";
      }
      return error instanceof ApiError ? error.message : "Erreur inattendue.";
    },
    [onLoggedOut],
  );

  useEffect(() => {
    apiFetch<Professional>("me", { token })
      .then((p) => {
        setPro(p);
        setAnchor((current) => current ?? todayKey(p.timezone));
      })
      .catch((error) => setProfileError(handleError(error)));
  }, [token, handleError]);

  const range = useMemo(() => {
    if (!anchor) return null;
    if (view === "day") return { from: anchor, to: anchor };
    if (view === "week") {
      const monday = startOfWeek(anchor);
      return { from: monday, to: addDays(monday, 6) };
    }
    const today = todayKey(tz);
    return { from: today, to: addDays(today, 30) };
  }, [view, anchor, tz]);

  // Clé de la requête en cours : tant que le résultat n'est pas celui de cette clé, on charge.
  const requestKey = range ? `${range.from}|${range.to}|${reload}` : null;
  const load: Load = profileError
    ? { status: "error", message: profileError }
    : requestKey === null || result?.key !== requestKey
      ? { status: "loading" }
      : result.error
        ? { status: "error", message: result.error }
        : { status: "ready", bookings: result.bookings };

  useEffect(() => {
    if (!range || !requestKey) return;
    const controller = new AbortController();
    apiFetch<AgendaBooking[]>(`bookings?from=${range.from}&to=${range.to}`, { token, signal: controller.signal })
      .then((bookings) => setResult({ key: requestKey, error: null, bookings }))
      .catch((error) => {
        if (error instanceof DOMException && error.name === "AbortError") return;
        setResult({ key: requestKey, error: handleError(error), bookings: [] });
      });
    return () => controller.abort();
  }, [range, requestKey, token, handleError]);

  async function act(booking: AgendaBooking, action: AgendaAction) {
    if (action.status === "cancelled_by_pro" && !window.confirm(`Annuler le rendez-vous de ${booking.customer.name} ?`)) return;
    setBusyId(booking.id);
    setActionError(null);
    try {
      await apiFetch(`bookings/${booking.id}`, { method: "PATCH", body: { status: action.status }, token });
      setReload((n) => n + 1);
    } catch (error) {
      setActionError(handleError(error));
    } finally {
      setBusyId(null);
    }
  }

  async function logout() {
    try {
      await apiFetch("auth/logout", { method: "POST", token });
    } catch {
      /* le jeton local est supprimé quoi qu'il arrive */
    }
    onLoggedOut();
  }

  const step = view === "week" ? 7 : 1;
  const title = pro ? (pro.business_name ?? pro.name) : "Mon agenda";

  return (
    <main className="page">
      <header className={styles.top}>
        <h1>{title}</h1>
        <button type="button" className="button buttonSecondary" onClick={logout}>
          Se déconnecter
        </button>
      </header>

      <div className={styles.views} role="group" aria-label="Affichage de l'agenda">
        {VIEWS.map((v) => (
          <button key={v.id} type="button" className={styles.view} aria-pressed={view === v.id} onClick={() => setView(v.id)}>
            {v.label}
          </button>
        ))}
      </div>

      {view !== "list" && anchor && range && (
        <div className={styles.nav}>
          <button type="button" className="button buttonSecondary" onClick={() => setAnchor(addDays(anchor, -step))} aria-label="Période précédente">
            ←
          </button>
          <span className={styles.period} aria-live="polite">
            {view === "day" ? formatDay(range.from) : `${formatDay(range.from)} – ${formatDay(range.to)}`}
          </span>
          <button type="button" className="button buttonSecondary" onClick={() => setAnchor(addDays(anchor, step))} aria-label="Période suivante">
            →
          </button>
          <button type="button" className="button buttonSecondary" onClick={() => setAnchor(todayKey(tz))}>
            Aujourd&apos;hui
          </button>
        </div>
      )}
      {view === "list" && <p className="muted">Rendez-vous des 30 prochains jours.</p>}

      {actionError && (
        <p role="alert" className="alert">
          {actionError}
        </p>
      )}

      {load.status === "loading" && <p className="muted">Chargement de l&apos;agenda…</p>}
      {load.status === "error" && (
        <div role="alert" className="alert">
          <p>{load.message}</p>
          <button type="button" className="button buttonSecondary" onClick={() => { setProfileError(null); setReload((n) => n + 1); }}>
            Réessayer
          </button>
        </div>
      )}
      {load.status === "ready" && load.bookings.length === 0 && <p className="card muted">Aucun rendez-vous sur cette période.</p>}
      {load.status === "ready" &&
        groupByDay(load.bookings, tz).map(({ day, bookings }) => (
          <section key={day} aria-labelledby={`day-${day}`}>
            <h2 id={`day-${day}`} className={styles.day}>
              {formatDay(day)}
            </h2>
            <ul className={styles.bookings}>
              {bookings.map((b) => (
                <li key={b.id} className="card">
                  <p className={styles.time}>
                    {formatTime(b.starts_at, tz)} – {formatTime(b.ends_at, tz)}
                    <span className={`badge ${styles[b.status]}`}>{STATUS_LABELS[b.status]}</span>
                  </p>
                  <p>
                    <strong>{b.customer.name}</strong> · {b.service.name} · acompte {formatXof(b.service.deposit_xof)}
                  </p>
                  <p>
                    <a href={whatsappLink(b.customer.phone_whatsapp)} target="_blank" rel="noopener noreferrer">
                      WhatsApp {b.customer.phone_whatsapp}
                    </a>
                  </p>
                  <div className={styles.actions}>
                    {actionsFor(b).map((a) => (
                      <button
                        key={a.status}
                        type="button"
                        className={`button ${a.status === "cancelled_by_pro" ? "buttonDanger" : "buttonSecondary"}`}
                        disabled={busyId === b.id}
                        onClick={() => act(b, a)}
                      >
                        {a.label}
                      </button>
                    ))}
                  </div>
                </li>
              ))}
            </ul>
          </section>
        ))}

      {pro && <ShareLink slug={pro.slug} />}
    </main>
  );
}
