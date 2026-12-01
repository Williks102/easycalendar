"use client";

import { useCallback, useEffect, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";

type Result<T> = { key: number; data: T | null; error: string | null };

/**
 * Charge une ressource de l'API avec ses trois états (chargement, erreur, prêt) et un
 * rechargement. Une réponse 401 (session expirée) déconnecte. L'état « chargement » est
 * déduit du compteur de requêtes : aucun setState synchrone dans l'effet.
 */
export function useApiData<T>(path: string, token: string, onLoggedOut: () => void) {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<Result<T> | null>(null);
  const [override, setOverride] = useState<{ key: number; data: T } | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    apiFetch<T>(path, { token, signal: controller.signal })
      .then((data) => setResult({ key: attempt, data, error: null }))
      .catch((error) => {
        if (error instanceof DOMException && error.name === "AbortError") return;
        if (error instanceof ApiError && error.status === 401) {
          onLoggedOut();
          return;
        }
        setResult({ key: attempt, data: null, error: error instanceof ApiError ? error.message : "Erreur inattendue." });
      });
    return () => controller.abort();
  }, [path, token, attempt, onLoggedOut]);

  const reload = useCallback(() => setAttempt((n) => n + 1), []);
  const current = result?.key === attempt ? result : null;
  const data = override?.key === attempt ? override.data : (current?.data ?? null);

  return {
    loading: current === null,
    error: current?.error ?? null,
    data,
    reload,
    /** Remplace les données affichées par une réponse déjà connue (évite un rechargement). */
    setData: (value: T) => setOverride({ key: attempt, data: value }),
  };
}
