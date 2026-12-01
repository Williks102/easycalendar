"use client";

import { useSyncExternalStore } from "react";
import { clearToken, getToken, setToken, subscribeToken } from "@/lib/session";
import Agenda from "./Agenda";
import Login from "./Login";

export default function DashboardPage() {
  // undefined côté serveur : on n'affiche pas la connexion avant d'avoir lu le stockage du navigateur.
  const token = useSyncExternalStore<string | null | undefined>(subscribeToken, getToken, () => undefined);

  if (token === undefined) {
    return (
      <main className="page">
        <p className="muted">Chargement…</p>
      </main>
    );
  }

  if (!token) return <Login onLoggedIn={setToken} />;

  return <Agenda token={token} onLoggedOut={clearToken} />;
}
