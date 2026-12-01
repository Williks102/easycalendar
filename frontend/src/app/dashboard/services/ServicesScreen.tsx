"use client";

import { FormEvent, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { formatXof } from "@/lib/format";
import { parseAmount } from "@/lib/hours";
import type { Service } from "@/lib/types";
import { useApiData } from "../useApiData";
import styles from "../screens.module.css";

export default function ServicesScreen({ token, onLoggedOut }: { token: string; onLoggedOut: () => void }) {
  const { data, loading, error, reload } = useApiData<Service[]>("services", token, onLoggedOut);
  const [editing, setEditing] = useState<Service | "new" | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);

  async function remove(service: Service) {
    if (!window.confirm(`Supprimer « ${service.name} » ?`)) return;
    setBusyId(service.id);
    setNotice(null);
    try {
      await apiFetch(`services/${service.id}`, { method: "DELETE", token });
      reload();
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : "Erreur inattendue.");
    } finally {
      setBusyId(null);
    }
  }

  async function toggleActive(service: Service) {
    setBusyId(service.id);
    setNotice(null);
    try {
      await apiFetch(`services/${service.id}`, { method: "PATCH", body: { is_active: !service.is_active }, token });
      reload();
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : "Erreur inattendue.");
    } finally {
      setBusyId(null);
    }
  }

  return (
    <main className="page">
      <h1>Mes services</h1>
      <p className="muted">Ce que vos clients peuvent réserver, avec le prix et l&apos;acompte à payer en ligne.</p>

      {notice && (
        <p role="alert" className="alert">
          {notice}
        </p>
      )}

      {loading && <p className="muted">Chargement des services…</p>}
      {error && (
        <div role="alert" className="alert">
          <p>{error}</p>
          <button type="button" className="button buttonSecondary" onClick={reload}>
            Réessayer
          </button>
        </div>
      )}
      {data && data.length === 0 && editing === null && (
        <p className="card muted">Vous n&apos;avez pas encore de service. Ajoutez le premier pour ouvrir les réservations.</p>
      )}

      {data && (
        <ul className={styles.list}>
          {data.map((service) => (
            <li key={service.id} className="card">
              {editing !== "new" && editing?.id === service.id ? (
                <ServiceForm
                  token={token}
                  initial={service}
                  onCancel={() => setEditing(null)}
                  onSaved={() => {
                    setEditing(null);
                    reload();
                  }}
                />
              ) : (
                <>
                  <p className={styles.itemTitle}>
                    {service.name} {!service.is_active && <span className="badge">Désactivé</span>}
                  </p>
                  <p className={styles.itemMeta}>
                    {service.duration_min} min · {formatXof(service.price_xof)} · acompte {formatXof(service.deposit_xof)}
                    {service.buffer_min > 0 && ` · pause de ${service.buffer_min} min après`}
                  </p>
                  <div className={styles.actions}>
                    <button type="button" className="button buttonSecondary" onClick={() => setEditing(service)}>
                      Modifier
                    </button>
                    <button type="button" className="button buttonSecondary" disabled={busyId === service.id} onClick={() => toggleActive(service)}>
                      {service.is_active ? "Désactiver" : "Réactiver"}
                    </button>
                    <button type="button" className="button buttonDanger" disabled={busyId === service.id} onClick={() => remove(service)}>
                      Supprimer
                    </button>
                  </div>
                </>
              )}
            </li>
          ))}
        </ul>
      )}

      {data &&
        (editing === "new" ? (
          <div className="card">
            <h2>Nouveau service</h2>
            <ServiceForm
              token={token}
              initial={null}
              onCancel={() => setEditing(null)}
              onSaved={() => {
                setEditing(null);
                reload();
              }}
            />
          </div>
        ) : (
          <button type="button" className="button" onClick={() => setEditing("new")}>
            Ajouter un service
          </button>
        ))}
    </main>
  );
}

type Errors = Partial<Record<"name" | "duration" | "price" | "deposit" | "buffer", string>>;

function ServiceForm({ token, initial, onCancel, onSaved }: { token: string; initial: Service | null; onCancel: () => void; onSaved: () => void }) {
  const [name, setName] = useState(initial?.name ?? "");
  const [duration, setDuration] = useState(String(initial?.duration_min ?? 60));
  const [price, setPrice] = useState(initial ? String(initial.price_xof) : "");
  const [deposit, setDeposit] = useState(initial ? String(initial.deposit_xof) : "");
  const [buffer, setBuffer] = useState(String(initial?.buffer_min ?? 0));
  const [errors, setErrors] = useState<Errors>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const next: Errors = {};
    const durationMin = parseAmount(duration);
    const priceXof = parseAmount(price);
    const depositXof = parseAmount(deposit);
    const bufferMin = parseAmount(buffer);

    if (!name.trim()) next.name = "Donnez un nom au service.";
    if (durationMin === null || durationMin < 5 || durationMin > 720) next.duration = "Durée entre 5 et 720 minutes.";
    if (priceXof === null) next.price = "Indiquez un prix en FCFA, sans décimales.";
    if (depositXof === null) next.deposit = "Indiquez un acompte en FCFA (0 si aucun).";
    else if (priceXof !== null && depositXof > priceXof) next.deposit = "L'acompte ne peut pas dépasser le prix.";
    if (bufferMin === null || bufferMin > 240) next.buffer = "Pause entre 0 et 240 minutes.";
    setErrors(next);
    setFormError(null);
    if (Object.keys(next).length > 0) return;

    setBusy(true);
    try {
      await apiFetch(initial ? `services/${initial.id}` : "services", {
        method: initial ? "PATCH" : "POST",
        token,
        body: { name: name.trim(), duration_min: durationMin, price_xof: priceXof, deposit_xof: depositXof, buffer_min: bufferMin },
      });
      onSaved();
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) {
        const first = (field: string) => e.fieldErrors[field]?.[0];
        setErrors({ name: first("name"), duration: first("duration_min"), price: first("price_xof"), deposit: first("deposit_xof"), buffer: first("buffer_min") });
        setFormError(Object.keys(e.fieldErrors).length === 0 ? e.message : null);
      } else {
        setFormError(e instanceof ApiError ? e.message : "Erreur inattendue.");
      }
    } finally {
      setBusy(false);
    }
  }

  const field = (id: string, label: string, value: string, set: (v: string) => void, error?: string, hint?: string, mode: "text" | "numeric" = "numeric") => (
    <label className="field">
      <span className="label">{label}</span>
      <input
        className="input"
        inputMode={mode}
        value={value}
        onChange={(e) => set(e.target.value)}
        aria-invalid={!!error}
        aria-describedby={error ? `err-${id}` : hint ? `hint-${id}` : undefined}
      />
      {error ? (
        <span id={`err-${id}`} className="hint" role="alert">
          {error}
        </span>
      ) : (
        hint && (
          <span id={`hint-${id}`} className="hint">
            {hint}
          </span>
        )
      )}
    </label>
  );

  return (
    <form onSubmit={submit} noValidate>
      {formError && (
        <p role="alert" className="alert">
          {formError}
        </p>
      )}
      {field("name", "Nom du service", name, setName, errors.name, undefined, "text")}
      <div className={`${styles.row} ${styles.row2}`}>
        {field("duration", "Durée (minutes)", duration, setDuration, errors.duration)}
        {field("buffer", "Pause après (minutes)", buffer, setBuffer, errors.buffer, "Temps de préparation avant le client suivant.")}
        {field("price", "Prix (FCFA)", price, setPrice, errors.price)}
        {field("deposit", "Acompte (FCFA)", deposit, setDeposit, errors.deposit, "Payé par mobile money à la réservation.")}
      </div>
      <div className={styles.actions}>
        <button type="submit" className="button" disabled={busy}>
          {busy ? "Enregistrement…" : "Enregistrer"}
        </button>
        <button type="button" className="button buttonSecondary" onClick={onCancel}>
          Annuler
        </button>
      </div>
    </form>
  );
}
