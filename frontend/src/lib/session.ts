/**
 * Jeton d'API du professionnel, gardé dans le navigateur. Il expire côté serveur (30 jours) et
 * est révoqué à la déconnexion. Le stockage peut être indisponible (navigation privée) : on
 * garde alors le jeton en mémoire pour la durée de l'onglet.
 */
const KEY = "easycalendar.token";
let memoryToken: string | null = null;

const listeners = new Set<() => void>();

/** Pour useSyncExternalStore : prévient les composants quand le jeton change. */
export function subscribeToken(listener: () => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

function notify() {
  listeners.forEach((listener) => listener());
}

export function getToken(): string | null {
  try {
    return window.localStorage.getItem(KEY) ?? memoryToken;
  } catch {
    return memoryToken;
  }
}

export function setToken(token: string): void {
  memoryToken = token;
  try {
    window.localStorage.setItem(KEY, token);
  } catch {
    /* mémoire seulement */
  }
  notify();
}

export function clearToken(): void {
  memoryToken = null;
  try {
    window.localStorage.removeItem(KEY);
  } catch {
    /* rien à effacer */
  }
  notify();
}
