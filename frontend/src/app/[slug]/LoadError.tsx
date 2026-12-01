"use client";

import { useRouter } from "next/navigation";

export function LoadError() {
  const router = useRouter();
  return (
    <main className="page">
      <h1>Page momentanément indisponible</h1>
      <p role="alert" className="alert">
        Nous n&apos;avons pas pu charger cette page. Ce n&apos;est pas une erreur de votre part.
      </p>
      <button type="button" className="button" onClick={() => router.refresh()}>
        Réessayer
      </button>
    </main>
  );
}
