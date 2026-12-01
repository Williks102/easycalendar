/**
 * Adresse de l'API Laravel (voir docs/API.md). Définie par NEXT_PUBLIC_API_URL,
 * sans slash final ; les routes sont versionnées sous /api/v1.
 */
export const API_BASE_URL = (process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000").replace(/\/+$/, "");

export function apiUrl(path: string): string {
  return `${API_BASE_URL}/api/v1/${path.replace(/^\/+/, "")}`;
}

/** Erreur renvoyée par l'API : statut HTTP, message en français et erreurs par champ (422). */
export class ApiError extends Error {
  constructor(
    public readonly status: number,
    message: string,
    public readonly fieldErrors: Record<string, string[]> = {},
  ) {
    super(message);
    this.name = "ApiError";
  }
}

type Options = { method?: string; body?: unknown; token?: string | null; signal?: AbortSignal };

/** Appel JSON de l'API. Lève une ApiError pour tout statut hors 2xx ; 204 renvoie undefined. */
export async function apiFetch<T>(path: string, { method = "GET", body, token, signal }: Options = {}): Promise<T> {
  let response: Response;
  try {
    response = await fetch(apiUrl(path), {
      method,
      signal,
      cache: "no-store",
      headers: {
        Accept: "application/json",
        ...(body !== undefined ? { "Content-Type": "application/json" } : {}),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === "AbortError") throw error;
    throw new ApiError(0, "Connexion impossible. Vérifiez votre réseau et réessayez.");
  }

  if (response.status === 204) return undefined as T;

  const data = await response.json().catch(() => null);
  if (!response.ok) {
    throw new ApiError(response.status, messageFor(response.status, data), data?.errors ?? {});
  }
  return data as T;
}

function messageFor(status: number, data: { message?: string; errors?: Record<string, string[]> } | null): string {
  const firstFieldError = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
  if (status === 429) return "Trop de tentatives. Patientez un instant avant de réessayer.";
  if (status >= 500) return "Le service rencontre un problème. Réessayez dans un instant.";
  return firstFieldError ?? data?.message ?? "Une erreur est survenue.";
}
