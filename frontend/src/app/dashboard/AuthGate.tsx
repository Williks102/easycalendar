"use client";

import { ReactNode, useSyncExternalStore } from "react";
import { clearToken, getToken, setToken, subscribeToken } from "@/lib/session";
import { apiFetch } from "@/lib/api";
import Login from "./Login";
import Nav from "./Nav";

/**
 * Enveloppe de toutes les pages de l'espace professionnel : connexion si besoin, sinon
 * navigation commune puis la page, qui reçoit le jeton et une fonction de déconnexion
 * (appelée aussi quand l'API répond 401, session expirée).
 */
export default function AuthGate({ children }: { children: (session: { token: string; logout: () => void }) => ReactNode }) {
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

  async function logout() {
    try {
      await apiFetch("auth/logout", { method: "POST", token });
    } catch {
      /* le jeton local est supprimé quoi qu'il arrive */
    }
    clearToken();
  }

  return (
    <>
      <Nav token={token} onLoggedOut={clearToken} />
      {children({ token, logout })}
    </>
  );
}
