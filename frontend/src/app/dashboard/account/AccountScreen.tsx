"use client";

import { FormEvent, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { normalizePhone } from "@/lib/phone";
import type { PayoutOperator, ProfessionalFull } from "@/lib/types";
import { useApiData } from "../useApiData";
import styles from "../screens.module.css";

const OPERATORS: { value: PayoutOperator; label: string }[] = [
  { value: "wave", label: "Wave" },
  { value: "orange", label: "Orange Money" },
  { value: "mtn", label: "MTN Mobile Money" },
  { value: "moov", label: "Moov Money" },
];

/** `onLoggedOut` révoque le jeton côté serveur puis le supprime ici : utilisé aussi pour « Se déconnecter ». */
export default function AccountScreen({ token, onLoggedOut }: { token: string; onLoggedOut: () => void }) {
  const { data, loading, error, reload, setData } = useApiData<ProfessionalFull>("me", token, onLoggedOut);

  return (
    <main className="page">
      <h1>Mon compte</h1>
      {loading && <p className="muted">Chargement…</p>}
      {error && (
        <div role="alert" className="alert">
          <p>{error}</p>
          <button type="button" className="button buttonSecondary" onClick={reload}>
            Réessayer
          </button>
        </div>
      )}
      {data && <AccountForm token={token} pro={data} onSaved={setData} />}
      <p>
        <button type="button" className="button buttonSecondary buttonBlock" onClick={onLoggedOut}>
          Se déconnecter
        </button>
      </p>
    </main>
  );
}

function AccountForm({ token, pro, onSaved }: { token: string; pro: ProfessionalFull; onSaved: (pro: ProfessionalFull) => void }) {
  const [businessName, setBusinessName] = useState(pro.business_name ?? "");
  const [address, setAddress] = useState(pro.address ?? "");
  const [whatsapp, setWhatsapp] = useState(pro.whatsapp_number ?? "");
  const [operator, setOperator] = useState<PayoutOperator | "">(pro.payout_operator ?? "");
  const [payoutPhone, setPayoutPhone] = useState(pro.payout_phone ?? "");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setSaved(false);
    setFormError(null);

    const next: Record<string, string> = {};
    const wa = whatsapp.trim() ? normalizePhone(whatsapp) : null;
    const payout = payoutPhone.trim() ? normalizePhone(payoutPhone) : null;
    if (whatsapp.trim() && !wa) next.whatsapp = "Numéro invalide. Exemple : 07 00 00 00 00.";
    if (payoutPhone.trim() && !payout) next.payoutPhone = "Numéro invalide. Exemple : 07 00 00 00 00.";
    if (operator && !payout) next.payoutPhone = "Indiquez le numéro qui recevra les paiements.";
    if (!operator && payout) next.operator = "Choisissez l'opérateur de ce numéro.";
    setErrors(next);
    if (Object.keys(next).length > 0) return;

    setBusy(true);
    try {
      const updated = await apiFetch<ProfessionalFull>("me", {
        method: "PATCH",
        token,
        body: {
          business_name: businessName.trim() || null,
          address: address.trim() || null,
          whatsapp_number: wa,
          payout_operator: operator || null,
          payout_phone: payout,
        },
      });
      onSaved(updated);
      setSaved(true);
    } catch (e) {
      if (e instanceof ApiError && e.status === 422 && Object.keys(e.fieldErrors).length > 0) {
        const first = (f: string) => e.fieldErrors[f]?.[0];
        setErrors({
          ...(first("whatsapp_number") ? { whatsapp: first("whatsapp_number") } : {}),
          ...(first("payout_phone") ? { payoutPhone: first("payout_phone") } : {}),
          ...(first("payout_operator") ? { operator: first("payout_operator") } : {}),
        });
      } else {
        setFormError(e instanceof ApiError ? e.message : "Erreur inattendue.");
      }
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={submit} noValidate>
      {formError && (
        <p role="alert" className="alert">
          {formError}
        </p>
      )}
      {saved && (
        <p role="status" className="alert alertSuccess">
          Modifications enregistrées.
        </p>
      )}

      <section className="card" aria-labelledby="acc-activity">
        <h2 id="acc-activity">Votre activité</h2>
        <label className="field">
          <span className="label">Nom de l&apos;activité</span>
          <input className="input" value={businessName} onChange={(e) => setBusinessName(e.target.value)} maxLength={160} placeholder={pro.name} />
          <span className="hint">Affiché en titre de votre page de réservation.</span>
        </label>
        <label className="field">
          <span className="label">Adresse</span>
          <input className="input" value={address} onChange={(e) => setAddress(e.target.value)} maxLength={255} autoComplete="street-address" />
          <span className="hint">Envoyée à vos clients dans la confirmation de rendez-vous.</span>
        </label>
        <label className="field">
          <span className="label">Numéro WhatsApp de l&apos;activité</span>
          <input className="input" type="tel" inputMode="tel" value={whatsapp} onChange={(e) => setWhatsapp(e.target.value)} placeholder="07 00 00 00 00" aria-invalid={!!errors.whatsapp} />
          {errors.whatsapp && (
            <span className="hint" role="alert">
              {errors.whatsapp}
            </span>
          )}
        </label>
        <p className="muted">
          Adresse de votre page : <strong>/{pro.slug}</strong>. Elle ne peut pas être modifiée, pour ne pas casser les liens et QR codes déjà partagés.
        </p>
      </section>

      <section className="card" aria-labelledby="acc-payout">
        <h2 id="acc-payout">Compte qui reçoit les paiements</h2>
        <fieldset className="field" style={{ border: 0, padding: 0, margin: "0 0 1rem" }}>
          <legend className="label">Opérateur mobile money</legend>
          <div className={styles.checks}>
            {OPERATORS.map((o) => (
              <label key={o.value} className={styles.radio}>
                <input type="radio" name="operator" checked={operator === o.value} onChange={() => setOperator(o.value)} />
                {o.label}
              </label>
            ))}
          </div>
          {errors.operator && (
            <span className="hint" role="alert">
              {errors.operator}
            </span>
          )}
        </fieldset>
        <label className="field">
          <span className="label">Numéro mobile money</span>
          <input className="input" type="tel" inputMode="tel" value={payoutPhone} onChange={(e) => setPayoutPhone(e.target.value)} placeholder="07 00 00 00 00" aria-invalid={!!errors.payoutPhone} />
          {errors.payoutPhone ? (
            <span className="hint" role="alert">
              {errors.payoutPhone}
            </span>
          ) : (
            <span className="hint">Les acomptes de vos clients seront versés sur ce numéro.</span>
          )}
        </label>
      </section>

      <button type="submit" className="button buttonBlock" disabled={busy}>
        {busy ? "Enregistrement…" : "Enregistrer"}
      </button>
    </form>
  );
}
