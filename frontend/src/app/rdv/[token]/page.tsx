import type { Metadata } from "next";
import { Suspense } from "react";
import ManageBooking from "./ManageBooking";

// Lien personnel reçu par message : jamais indexé.
export const metadata: Metadata = { title: "Mon rendez-vous", robots: { index: false, follow: false } };

export default function ManagePage({ params }: PageProps<"/rdv/[token]">) {
  return (
    <Suspense
      fallback={
        <main className="page">
          <p className="muted">Chargement de votre rendez-vous…</p>
        </main>
      }
    >
      <Token params={params} />
    </Suspense>
  );
}

async function Token({ params }: { params: PageProps<"/rdv/[token]">["params"] }) {
  const { token } = await params;
  return <ManageBooking token={token} />;
}
