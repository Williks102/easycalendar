"use client";

import { FormEvent, useEffect, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { addDays, formatDay, formatTime, formatXof, todayKey } from "@/lib/format";
import { OPERATORS } from "@/lib/operators";
import { normalizePhone } from "@/lib/phone";
import type { CreatedBooking, PayoutOperator, PublicProfile, PublicService, SlotsResponse } from "@/lib/types";
import PaymentPanel from "./PaymentPanel";
import styles from "./booking.module.css";

type SlotsResult = { key: string; error: string | null; slots: string[] };

const MAX_DAYS_AHEAD = 90;

export default function BookingFlow({ profile }: { profile: PublicProfile }) {
  const tz = profile.timezone;
  const today = todayKey(tz);

  const [service, setService] = useState<PublicService | null>(null);
  const [date, setDate] = useState(today);
  const [result, setResult] = useState<SlotsResult | null>(null);
  const [reload, setReload] = useState(0);
  const [slot, setSlot] = useState<string | null>(null);

  const [name, setName] = useState("");
  const [phone, setPhone] = useState("");
  const [consent, setConsent] = useState(false);
  const [operator, setOperator] = useState<PayoutOperator | "">("");
  const [submitting, setSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  // Affiché dans la section des créneaux : le formulaire se referme quand le créneau est repris.
  const [slotTaken, setSlotTaken] = useState(false);
  const [fieldErrors, setFieldErrors] = useState<{ name?: string; phone?: string; consent?: string; operator?: string }>({});
  const [booking, setBooking] = useState<CreatedBooking | null>(null);

  // Clé de la requête en cours : tant que le résultat n'est pas celui de cette clé, on charge.
  const requestKey = service ? `${service.id}|${date}|${reload}` : null;
  const slotsState =
    requestKey === null
      ? ({ status: "idle" } as const)
      : result?.key !== requestKey
        ? ({ status: "loading" } as const)
        : result.error
          ? ({ status: "error", message: result.error } as const)
          : ({ status: "ready", slots: result.slots } as const);

  // Créneaux libres du service et du jour choisis.
  useEffect(() => {
    if (!service || !requestKey) return;
    const controller = new AbortController();

    apiFetch<SlotsResponse>(`public/${profile.slug}/slots?service_id=${service.id}&date=${date}`, {
      signal: controller.signal,
    })
      .then((data) => setResult({ key: requestKey, error: null, slots: data.slots }))
      .catch((error) => {
        if (error instanceof DOMException && error.name === "AbortError") return;
        setResult({ key: requestKey, error: error instanceof ApiError ? error.message : "Erreur inattendue.", slots: [] });
      });

    return () => controller.abort();
  }, [service, date, requestKey, profile.slug]);

  function chooseService(s: PublicService) {
    setService(s);
    setSlot(null);
    setSlotTaken(false);
  }

  function chooseDate(value: string) {
    setDate(value);
    setSlot(null);
    setSlotTaken(false);
  }

  function chooseSlot(value: string) {
    setSlot(value);
    setSlotTaken(false);
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!service || !slot) return;

    const errors: typeof fieldErrors = {};
    const e164 = normalizePhone(phone);
    if (!name.trim()) errors.name = "Indiquez votre nom.";
    if (!e164) errors.phone = "Numéro invalide. Exemple : 07 00 00 00 00.";
    if (!consent) errors.consent = "Cochez la case pour recevoir la confirmation et les rappels.";
    if (service.deposit_xof > 0 && !operator) errors.operator = "Choisissez l'opérateur avec lequel vous payez l'acompte.";
    setFieldErrors(errors);
    setFormError(null);
    if (Object.keys(errors).length > 0 || !e164) return;

    setSubmitting(true);
    try {
      const created = await apiFetch<CreatedBooking>(`public/${profile.slug}/bookings`, {
        method: "POST",
        body: { service_id: service.id, starts_at: slot, customer: { name: name.trim(), phone: e164 }, ...(operator ? { operator } : {}) },
      });
      setBooking(created);
    } catch (error) {
      if (error instanceof ApiError && error.status === 409) {
        setSlotTaken(true);
        setSlot(null);
        setReload((n) => n + 1);
      } else if (error instanceof ApiError && error.status === 422 && error.fieldErrors["operator"]) {
        setFieldErrors({ operator: error.fieldErrors["operator"][0] });
      } else if (error instanceof ApiError && error.status === 422 && error.fieldErrors["customer.phone"]) {
        setFieldErrors({ phone: "Numéro invalide. Exemple : 07 00 00 00 00." });
      } else {
        setFormError(error instanceof ApiError ? error.message : "Erreur inattendue.");
      }
    } finally {
      setSubmitting(false);
    }
  }

  const title = profile.business_name ?? profile.name;

  if (booking && service) {
    return <PaymentPanel created={booking} title={title} day={date} timeZone={tz} />;
  }

  return (
    <main className="page">
      <header className={styles.header}>
        <h1>{title}</h1>
        {profile.address && <p className="muted">{profile.address}</p>}
      </header>

      <section aria-labelledby="step-service" className="card">
        <h2 id="step-service">1. Choisissez un service</h2>
        {profile.services.length === 0 ? (
          <p className="muted">Aucun service n&apos;est proposé pour le moment.</p>
        ) : (
          <ul className={styles.list}>
            {profile.services.map((s) => (
              <li key={s.id}>
                <button
                  type="button"
                  className={styles.choice}
                  aria-pressed={service?.id === s.id}
                  onClick={() => chooseService(s)}
                >
                  <span className={styles.choiceTitle}>{s.name}</span>
                  <span className="muted">
                    {s.duration_min} min · {formatXof(s.price_xof)} · acompte {formatXof(s.deposit_xof)}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </section>

      {service && (
        <section aria-labelledby="step-slot" className="card">
          <h2 id="step-slot">2. Choisissez un jour et une heure</h2>
          {slotTaken && (
            <p role="alert" className="alert">
              Ce créneau vient d&apos;être pris. Choisissez-en un autre.
            </p>
          )}
          <label className="field">
            <span className="label">Jour</span>
            <input
              className="input"
              type="date"
              value={date}
              min={today}
              max={addDays(today, MAX_DAYS_AHEAD)}
              onChange={(e) => e.target.value && chooseDate(e.target.value)}
            />
          </label>

          {slotsState.status === "loading" && <p className="muted">Chargement des créneaux…</p>}
          {slotsState.status === "error" && (
            <div role="alert" className="alert">
              <p>{slotsState.message}</p>
              <button type="button" className="button buttonSecondary" onClick={() => setReload((n) => n + 1)}>
                Réessayer
              </button>
            </div>
          )}
          {slotsState.status === "ready" && slotsState.slots.length === 0 && (
            <p className="muted">Aucun créneau libre ce jour-là. Essayez un autre jour.</p>
          )}
          {slotsState.status === "ready" && slotsState.slots.length > 0 && (
            <ul className={styles.slots} aria-label="Créneaux libres">
              {slotsState.slots.map((s) => (
                <li key={s}>
                  <button type="button" className={styles.slot} aria-pressed={slot === s} onClick={() => chooseSlot(s)}>
                    {formatTime(s, tz)}
                  </button>
                </li>
              ))}
            </ul>
          )}
        </section>
      )}

      {service && slot && (
        <form aria-labelledby="step-contact" className="card" onSubmit={submit} noValidate>
          <h2 id="step-contact">3. Vos coordonnées</h2>
          {formError && (
            <p role="alert" className="alert">
              {formError}
            </p>
          )}

          <label className="field">
            <span className="label">Nom</span>
            <input
              className="input"
              value={name}
              onChange={(e) => setName(e.target.value)}
              autoComplete="name"
              maxLength={120}
              aria-invalid={!!fieldErrors.name}
              aria-describedby={fieldErrors.name ? "err-name" : undefined}
            />
            {fieldErrors.name && (
              <span id="err-name" className="hint" role="alert">
                {fieldErrors.name}
              </span>
            )}
          </label>

          <label className="field">
            <span className="label">Numéro WhatsApp</span>
            <input
              className="input"
              type="tel"
              inputMode="tel"
              value={phone}
              onChange={(e) => setPhone(e.target.value)}
              autoComplete="tel"
              placeholder="07 00 00 00 00"
              aria-invalid={!!fieldErrors.phone}
              aria-describedby={fieldErrors.phone ? "err-phone" : "hint-phone"}
            />
            {fieldErrors.phone ? (
              <span id="err-phone" className="hint" role="alert">
                {fieldErrors.phone}
              </span>
            ) : (
              <span id="hint-phone" className="hint">
                Vous y recevrez la confirmation et les rappels.
              </span>
            )}
          </label>

          {service.deposit_xof > 0 && (
            <fieldset className="field" style={{ border: 0, padding: 0 }} aria-describedby={fieldErrors.operator ? "err-operator" : undefined}>
              <legend className="label">Payer l&apos;acompte avec</legend>
              <div className={styles.operators}>
                {OPERATORS.map((o) => (
                  <label key={o.value} className={styles.operator}>
                    <input type="radio" name="operator" checked={operator === o.value} onChange={() => setOperator(o.value)} />
                    {o.label}
                  </label>
                ))}
              </div>
              {fieldErrors.operator && (
                <span id="err-operator" className="hint" role="alert">
                  {fieldErrors.operator}
                </span>
              )}
            </fieldset>
          )}

          <label className={styles.consent}>
            <input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} />
            <span>J&apos;accepte de recevoir des messages WhatsApp ou SMS liés à mon rendez-vous.</span>
          </label>
          {fieldErrors.consent && (
            <p className="hint" role="alert">
              {fieldErrors.consent}
            </p>
          )}

          <p className="muted">
            {formatDay(date)} à {formatTime(slot, tz)} · {service.name} · acompte {formatXof(service.deposit_xof)}
          </p>
          <button type="submit" className="button buttonBlock" disabled={submitting}>
            {submitting ? "Réservation…" : service.deposit_xof > 0 ? "Réserver et payer l'acompte" : "Réserver ce créneau"}
          </button>
        </form>
      )}
    </main>
  );
}
