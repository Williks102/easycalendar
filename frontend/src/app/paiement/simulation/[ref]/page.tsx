import type { Metadata } from "next";
import { Suspense } from "react";
import Simulation from "./Simulation";

export const metadata: Metadata = { title: "Simulation de paiement", robots: { index: false } };

export default function SimulationPage({ params }: PageProps<"/paiement/simulation/[ref]">) {
  return (
    <Suspense
      fallback={
        <main className="page">
          <p className="muted">Chargement…</p>
        </main>
      }
    >
      <Ref params={params} />
    </Suspense>
  );
}

async function Ref({ params }: { params: PageProps<"/paiement/simulation/[ref]">["params"] }) {
  const { ref } = await params;
  return <Simulation reference={ref} />;
}
