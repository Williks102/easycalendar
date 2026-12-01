"use client";

import { FormEvent, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { normalizePhone } from "@/lib/phone";
import type { Professional } from "@/lib/types";

type Step = "phone" | "code";

export default function Login({ onLoggedIn }: { onLoggedIn: (token: string) => void }) {
  const [step, setStep] = useState<Step>("phone");
  const [phone, setPhone] = useState("");
  const [code, setCode] = useState("");
  const [needsAccount, setNeedsAccount] = useState(false);
  const [name, setName] = useState("");
  const [slug, setSlug] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  const e164 = normalizePhone(phone);

  async function requestCode(event: FormEvent) {
    event.preventDefault();
    if (!e164) {
      setError("Numéro invalide. Exemple : 07 00 00 00 00.");
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await apiFetch("auth/otp/request", { method: "POST", body: { phone: e164 } });
      setStep("code");
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "Erreur inattendue.");
    } finally {
      setBusy(false);
    }
  }

  async function verify(event: FormEvent) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    setFieldErrors({});
    try {
      const body: Record<string, string> = { phone: e164 ?? "", code };
      if (needsAccount) Object.assign(body, { name: name.trim(), slug: slug.trim().toLowerCase() });
      const result = await apiFetch<{ token: string; professional: Professional }>("auth/otp/verify", {
        method: "POST",
        body,
      });
      onLoggedIn(result.token);
    } catch (e) {
      if (!(e instanceof ApiError)) {
        setError("Erreur inattendue.");
      } else if (e.fieldErrors.code) {
        setNeedsAccount(false);
        setError("Code invalide ou expiré. Redemandez un code si besoin.");
      } else if (e.fieldErrors.name || e.fieldErrors.slug) {
        // Code valide mais pas encore de compte pour ce numéro : on demande le nom et l'identifiant.
        setNeedsAccount(true);
        setFieldErrors({
          ...(needsAccount && e.fieldErrors.name ? { name: e.fieldErrors.name[0] } : {}),
          ...(needsAccount && e.fieldErrors.slug ? { slug: e.fieldErrors.slug[0] } : {}),
        });
      } else {
        setError(e.message);
      }
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="page">
      <h1>Espace professionnel</h1>
      <p className="muted">Connectez-vous avec votre numéro. Si vous n&apos;avez pas encore de compte, il sera créé.</p>

      {error && (
        <p role="alert" className="alert">
          {error}
        </p>
      )}

      {step === "phone" ? (
        <form className="card" onSubmit={requestCode} noValidate>
          <label className="field">
            <span className="label">Numéro de téléphone</span>
            <input
              className="input"
              type="tel"
              inputMode="tel"
              autoComplete="tel"
              placeholder="07 00 00 00 00"
              value={phone}
              onChange={(e) => setPhone(e.target.value)}
            />
            <span className="hint">Vous recevrez un code de vérification.</span>
          </label>
          <button type="submit" className="button buttonBlock" disabled={busy}>
            {busy ? "Envoi…" : "Recevoir un code"}
          </button>
        </form>
      ) : (
        <form className="card" onSubmit={verify} noValidate>
          <p className="muted">Code envoyé au {e164}.</p>
          <label className="field">
            <span className="label">Code à 6 chiffres</span>
            <input
              className="input"
              inputMode="numeric"
              autoComplete="one-time-code"
              maxLength={6}
              value={code}
              onChange={(e) => setCode(e.target.value.replace(/\D/g, ""))}
            />
          </label>

          {needsAccount && (
            <>
              <p className="alert alertSuccess">Nouveau numéro : choisissez le nom et l&apos;adresse de votre page.</p>
              <label className="field">
                <span className="label">Votre nom ou celui de votre activité</span>
                <input className="input" value={name} onChange={(e) => setName(e.target.value)} maxLength={120} />
                {fieldErrors.name && (
                  <span className="hint" role="alert">
                    {fieldErrors.name}
                  </span>
                )}
              </label>
              <label className="field">
                <span className="label">Identifiant de votre page</span>
                <input
                  className="input"
                  value={slug}
                  onChange={(e) => setSlug(e.target.value)}
                  autoCapitalize="none"
                  placeholder="salon-ama"
                  maxLength={60}
                />
                <span className="hint">Lettres minuscules, chiffres et tirets. Vos clients réserveront sur /{slug || "salon-ama"}.</span>
                {fieldErrors.slug && (
                  <span className="hint" role="alert">
                    {fieldErrors.slug}
                  </span>
                )}
              </label>
            </>
          )}

          <button type="submit" className="button buttonBlock" disabled={busy || code.length !== 6}>
            {busy ? "Vérification…" : needsAccount ? "Créer mon compte" : "Se connecter"}
          </button>
          <p>
            <button
              type="button"
              className="button buttonSecondary buttonBlock"
              onClick={() => {
                setStep("phone");
                setCode("");
                setNeedsAccount(false);
                setError(null);
              }}
            >
              Changer de numéro
            </button>
          </p>
        </form>
      )}
    </main>
  );
}
