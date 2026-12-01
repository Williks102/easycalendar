import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { Suspense } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import type { PublicProfile } from "@/lib/types";
import BookingFlow from "./BookingFlow";
import { LoadError } from "./LoadError";

async function loadProfile(slug: string): Promise<PublicProfile | "error"> {
  try {
    return await apiFetch<PublicProfile>(`public/${encodeURIComponent(slug)}`);
  } catch (error) {
    if (error instanceof ApiError && error.status === 404) notFound();
    // Une panne ne doit jamais s'afficher comme « introuvable ».
    return "error";
  }
}

export async function generateMetadata({ params }: PageProps<"/[slug]">): Promise<Metadata> {
  const { slug } = await params;
  const profile = await loadProfile(slug);
  if (profile === "error") return { title: "Réserver un rendez-vous" };
  const title = profile.business_name ?? profile.name;
  return { title: `Réserver chez ${title}`, description: `Prenez rendez-vous en ligne chez ${title}.` };
}

// La page est synchrone : seule la région qui lit params et appelle l'API est derrière Suspense.
export default function BookingPage({ params }: PageProps<"/[slug]">) {
  return (
    <Suspense
      fallback={
        <main className="page">
          <p className="muted">Chargement de la page de réservation…</p>
        </main>
      }
    >
      <Profile params={params} />
    </Suspense>
  );
}

async function Profile({ params }: { params: PageProps<"/[slug]">["params"] }) {
  const { slug } = await params;
  const profile = await loadProfile(slug);

  if (profile === "error") return <LoadError />;

  return <BookingFlow profile={profile} />;
}
