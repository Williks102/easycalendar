"use client";

import { FormEvent, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { formatDay, todayKey } from "@/lib/format";
import { WEEKDAYS, copyDay, rulesToWeek, toTimeInput, validateDay, weekToRules, type Range } from "@/lib/hours";
import type { AvailabilityException, AvailabilityResponse } from "@/lib/types";
import { useApiData } from "../useApiData";
import styles from "../screens.module.css";

export default function HoursScreen({ token, onLoggedOut }: { token: string; onLoggedOut: () => void }) {
  const { data, loading, error, reload, setData } = useApiData<AvailabilityResponse>("availability", token, onLoggedOut);
  // Le message vit ici : l'éditeur est recréé à chaque enregistrement (clé = règles), son état local serait perdu.
  const [saved, setSaved] = useState(false);

  return (
    <main className="page">
      <h1>Mes horaires</h1>
      <p className="muted">Vos clients ne peuvent réserver que pendant ces plages. Un jour sans plage est fermé.</p>

      {loading && <p className="muted">Chargement des horaires…</p>}
      {error && (
        <div role="alert" className="alert">
          <p>{error}</p>
          <button type="button" className="button buttonSecondary" onClick={reload}>
            Réessayer
          </button>
        </div>
      )}
      {data && (
        <>
          {saved && (
            <p role="status" className="alert alertSuccess">
              Horaires enregistrés.
            </p>
          )}
          <WeekEditor
            key={JSON.stringify(data.rules)}
            token={token}
            initial={rulesToWeek(data.rules)}
            onSaved={(response) => {
              setData(response);
              setSaved(true);
            }}
            onEdit={() => setSaved(false)}
          />
          <Exceptions token={token} exceptions={data.exceptions} onChanged={reload} />
        </>
      )}
    </main>
  );
}

function WeekEditor({
  token,
  initial,
  onSaved,
  onEdit,
}: {
  token: string;
  initial: Range[][];
  onSaved: (data: AvailabilityResponse) => void;
  onEdit: () => void;
}) {
  const [week, setWeek] = useState<Range[][]>(initial);
  const [dayErrors, setDayErrors] = useState<Record<number, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const edit = (day: number, ranges: Range[]) => {
    setWeek((w) => w.map((r, i) => (i === day ? ranges : r)));
    onEdit();
  };

  async function submit(event: FormEvent) {
    event.preventDefault();
    onEdit();
    setFormError(null);

    const errors: Record<number, string> = {};
    week.forEach((ranges, day) => {
      const message = validateDay(ranges);
      if (message) errors[day] = message;
    });
    setDayErrors(errors);
    if (Object.keys(errors).length > 0) return;

    setBusy(true);
    try {
      const response = await apiFetch<AvailabilityResponse>("availability", { method: "PUT", token, body: { rules: weekToRules(week) } });
      onSaved(response);
    } catch (e) {
      setFormError(e instanceof ApiError ? e.message : "Erreur inattendue.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="card" onSubmit={submit} noValidate aria-labelledby="week-title">
      <h2 id="week-title">Semaine type</h2>
      {formError && (
        <p role="alert" className="alert">
          {formError}
        </p>
      )}
      {WEEKDAYS.map((name, day) => (
        <section key={name} className={styles.day} aria-labelledby={`day-${day}`}>
          <div className={styles.dayHead}>
            <h3 id={`day-${day}`} className={styles.dayName}>
              {name} {week[day].length === 0 && <span className="muted">· fermé</span>}
            </h3>
            <div className={styles.actions} style={{ marginTop: 0 }}>
              <button type="button" className="button buttonSecondary" onClick={() => edit(day, [...week[day], { start: "09:00", end: "17:00" }])}>
                Ajouter une plage
              </button>
              {week[day].length > 0 && (
                <button
                  type="button"
                  className="button buttonSecondary"
                  onClick={() => {
                    if (!window.confirm(`Copier les horaires du ${name.toLowerCase()} sur tous les autres jours ?`)) return;
                    setWeek(copyDay(week, day, [0, 1, 2, 3, 4, 5, 6].filter((d) => d !== day)));
                    onEdit();
                  }}
                >
                  Copier sur la semaine
                </button>
              )}
            </div>
          </div>

          {week[day].map((range, i) => (
            <div key={i} className={styles.range}>
              <label className="field">
                <span className="label">
                  <span className="srOnly">{name} : </span>De
                </span>
                <input
                  className="input"
                  type="time"
                  value={range.start}
                  onChange={(e) => edit(day, week[day].map((r, j) => (j === i ? { ...r, start: e.target.value } : r)))}
                />
              </label>
              <label className="field">
                <span className="label">
                  <span className="srOnly">{name} : </span>À
                </span>
                <input
                  className="input"
                  type="time"
                  value={range.end}
                  onChange={(e) => edit(day, week[day].map((r, j) => (j === i ? { ...r, end: e.target.value } : r)))}
                />
              </label>
              <button type="button" className="button buttonDanger" aria-label={`Retirer la plage ${i + 1} du ${name.toLowerCase()}`} onClick={() => edit(day, week[day].filter((_, j) => j !== i))}>
                Retirer
              </button>
            </div>
          ))}
          {dayErrors[day] && (
            <p role="alert" className="hint">
              {dayErrors[day]}
            </p>
          )}
        </section>
      ))}

      <button type="submit" className="button buttonBlock" disabled={busy}>
        {busy ? "Enregistrement…" : "Enregistrer les horaires"}
      </button>
    </form>
  );
}

function Exceptions({ token, exceptions, onChanged }: { token: string; exceptions: AvailabilityException[]; onChanged: () => void }) {
  const today = todayKey();
  const upcoming = exceptions.filter((e) => e.date >= today);

  const [date, setDate] = useState("");
  const [type, setType] = useState<"closed" | "custom">("closed");
  const [start, setStart] = useState("09:00");
  const [end, setEnd] = useState("13:00");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function add(event: FormEvent) {
    event.preventDefault();
    setError(null);
    if (!date) return setError("Choisissez une date.");
    if (type === "custom" && (!start || !end || end <= start)) return setError("L'heure de fin doit suivre l'heure de début.");

    setBusy(true);
    try {
      await apiFetch("availability/exceptions", {
        method: "POST",
        token,
        body: type === "closed" ? { date, type } : { date, type, start_time: start, end_time: end },
      });
      setDate("");
      onChanged();
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "Erreur inattendue.");
    } finally {
      setBusy(false);
    }
  }

  async function remove(id: number) {
    setError(null);
    try {
      await apiFetch(`availability/exceptions/${id}`, { method: "DELETE", token });
      onChanged();
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "Erreur inattendue.");
    }
  }

  return (
    <section className="card" aria-labelledby="exc-title">
      <h2 id="exc-title">Congés et horaires spéciaux</h2>
      <p className="muted">Une date ici remplace la semaine type ce jour-là. Un nouvel ajout sur la même date remplace l&apos;ancien.</p>

      {error && (
        <p role="alert" className="alert">
          {error}
        </p>
      )}

      {upcoming.length === 0 ? (
        <p className="muted">Aucun congé prévu.</p>
      ) : (
        <ul className={styles.list}>
          {upcoming.map((e) => (
            <li key={e.id} className={styles.range} style={{ alignItems: "center", justifyContent: "space-between" }}>
              <span>
                <strong>{formatDay(e.date)}</strong> ·{" "}
                {e.type === "closed" ? "fermé" : `ouvert de ${toTimeInput(e.start_time ?? "")} à ${toTimeInput(e.end_time ?? "")}`}
              </span>
              <button type="button" className="button buttonDanger" aria-label={`Supprimer l'exception du ${formatDay(e.date)}`} onClick={() => remove(e.id)}>
                Supprimer
              </button>
            </li>
          ))}
        </ul>
      )}

      <form onSubmit={add} noValidate>
        <label className="field">
          <span className="label">Date</span>
          <input className="input" type="date" value={date} min={today} onChange={(e) => setDate(e.target.value)} />
        </label>
        <fieldset className="field" style={{ border: 0, padding: 0 }}>
          <legend className="label">Ce jour-là</legend>
          <div className={styles.checks}>
            <label className={styles.radio}>
              <input type="radio" name="exception-type" checked={type === "closed"} onChange={() => setType("closed")} />
              Fermé
            </label>
            <label className={styles.radio}>
              <input type="radio" name="exception-type" checked={type === "custom"} onChange={() => setType("custom")} />
              Horaires spéciaux
            </label>
          </div>
        </fieldset>
        {type === "custom" && (
          <div className={styles.range}>
            <label className="field">
              <span className="label">De</span>
              <input className="input" type="time" value={start} onChange={(e) => setStart(e.target.value)} />
            </label>
            <label className="field">
              <span className="label">À</span>
              <input className="input" type="time" value={end} onChange={(e) => setEnd(e.target.value)} />
            </label>
          </div>
        )}
        <button type="submit" className="button" disabled={busy}>
          {busy ? "Ajout…" : "Ajouter"}
        </button>
      </form>
    </section>
  );
}
