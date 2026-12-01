"use client";

import Link from "next/link";
import type { AvailabilityResponse, ProfessionalFull, Service } from "@/lib/types";
import { useApiData } from "./useApiData";
import styles from "./screens.module.css";

/**
 * Étapes pour ouvrir les réservations : un service actif, des horaires, un compte de versement.
 * Disparaît quand tout est prêt ; discret en cas d'erreur de chargement (l'agenda reste utilisable).
 */
export default function SetupChecklist({ token, onLoggedOut }: { token: string; onLoggedOut: () => void }) {
  const services = useApiData<Service[]>("services", token, onLoggedOut);
  const availability = useApiData<AvailabilityResponse>("availability", token, onLoggedOut);
  const me = useApiData<ProfessionalFull>("me", token, onLoggedOut);

  if (!services.data || !availability.data || !me.data) return null;

  const steps = [
    { done: services.data.some((s) => s.is_active), label: "Ajouter un service", href: "/dashboard/services" },
    { done: availability.data.rules.length > 0, label: "Définir vos horaires", href: "/dashboard/hours" },
    { done: !!me.data.payout_operator && !!me.data.payout_phone, label: "Indiquer où recevoir les paiements", href: "/dashboard/account" },
  ];
  if (steps.every((s) => s.done)) return null;

  return (
    <section className="card" aria-labelledby="setup-title">
      <h2 id="setup-title">Pour ouvrir les réservations</h2>
      <ol className={styles.progress}>
        {steps.map((step) => (
          <li key={step.href}>
            {step.done ? (
              <span className={styles.done}>✓ {step.label} — fait</span>
            ) : (
              <Link href={step.href}>{step.label}</Link>
            )}
          </li>
        ))}
      </ol>
    </section>
  );
}
