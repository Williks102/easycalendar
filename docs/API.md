# API REST

Base : `/api/v1`. Réponses JSON. Authentification par jeton (Laravel Sanctum) côté professionnel. Routes publiques limitées en débit.

| Méthode et route | Rôle | Accès |
| --- | --- | --- |
| `POST /auth/otp/request` | Envoie un code OTP par SMS ou WhatsApp | Public |
| `POST /auth/otp/verify` | Vérifie le code, renvoie le jeton ; crée le compte au premier passage | Public |
| `POST /auth/logout` | Révoque le jeton courant | Pro |
| `GET /public/{slug}` | Profil du pro et services actifs | Public |
| `GET /public/{slug}/slots?service_id=&date=` | Créneaux libres d'un jour | Public |
| `POST /public/{slug}/bookings` | Crée un rendez-vous `pending_payment` et lance le paiement | Public |
| `GET /public/bookings/{cancel_token}` | Consulte un rendez-vous | Public (jeton) |
| `POST /public/bookings/{cancel_token}/cancel` | Annule selon la politique | Public (jeton) |
| `POST /public/bookings/{cancel_token}/reschedule` | Reporte sur un nouveau créneau (acompte reporté) | Public (jeton) |
| `GET /me`, `PATCH /me` | Profil, slug, compte de paiement | Pro |
| `GET/POST/PATCH/DELETE /services` | Gère les services | Pro |
| `GET/PUT /availability` | Horaires hebdomadaires (`PUT` remplace tout) ; `GET` renvoie aussi les exceptions | Pro |
| `POST /availability/exceptions`, `DELETE /availability/exceptions/{id}` | Congés et horaires spéciaux (une exception par jour : un nouveau `POST` sur la même date remplace l'ancienne et répond `200` au lieu de `201` ; pour `closed`, les horaires envoyés sont ignorés) | Pro |
| `GET /bookings?from=&to=&status=` | Agenda et liste (`from` et `to` : jours `Y-m-d` inclus, par défaut aujourd'hui + 7 jours, 93 jours au plus) | Pro |
| `PATCH /bookings/{id}` | `{ "status": "cancelled_by_pro" \| "completed" \| "no_show" }` | Pro |
| `POST /webhooks/payments/{provider}` | Notification de paiement (signature vérifiée) | Agrégateur |
| `POST /webhooks/whatsapp` | Statuts de livraison des messages | WhatsApp |

Les routes d'administration (liste des professionnels, suspension, remboursements manuels) sont à définir dans le lot 3.

## Exemple : création d'un rendez-vous

```json
POST /api/v1/public/salon-ama/bookings
{
  "service_id": 12,
  "starts_at": "2026-12-02T09:30:00Z",
  "customer": { "name": "Koné Awa", "phone": "+2250700000000" },
  "operator": "wave"
}

201 Created
{
  "booking_id": 481,
  "status": "pending_payment",
  "hold_expires_at": "2026-12-02T08:41:00Z",
  "payment": { "amount_xof": 3000, "checkout_url": "https://..." }
}
```

## Erreurs

| Code | Cas |
| --- | --- |
| `409` | Le créneau vient d'être pris |
| `422` | Données invalides |
| `429` | Trop de requêtes |

## Authentification (lot 1)

- `POST /auth/otp/request` `{ "phone": "+225..." }` → `202`. Code à 6 chiffres, valable 10 minutes, à usage unique. Au plus 5 essais par fenêtre de 10 minutes, comptés depuis la première demande : redemander un code ne redonne pas d'essais. Limites : 3 demandes par 10 minutes et par numéro, 10 par IP (`429`).
- `POST /auth/otp/verify` `{ "phone", "code" }` → `200` avec `{ token, professional }` si le compte existe. Le code est vérifié en premier : code faux ou expiré → `422` sur `code`, que le numéro ait un compte ou non. Sans compte, `name` et `slug` sont obligatoires (`business_name` et `password` facultatifs) : le compte est créé et la réponse est `201`. S'ils manquent ou si le slug est pris → `422`, et le code reste valable pour renvoyer la requête corrigée.
- Les jetons expirent après `SANCTUM_EXPIRATION` minutes (30 jours par défaut) ; les jetons expirés sont purgés chaque jour.
- Un compte `suspended` reçoit `403` partout.
- L'envoi du code passe par l'interface `OtpSender` ; tant que le fournisseur n'est pas choisi (décision 5), le code est écrit dans les journaux.
- Un identifiant non numérique dans l'URL (`/services/abc`) renvoie `404`.
- `DELETE /services/{id}` renvoie `409` si le service a déjà des rendez-vous : le désactiver (`is_active`) à la place.

## Réservation publique (lot 2)

- `GET /public/{slug}` : profil (nom, adresse, fuseau) et services actifs. Le téléphone du professionnel n'est jamais renvoyé. Un compte suspendu ou inconnu → `404`.
- `GET /public/{slug}/slots?service_id=&date=YYYY-MM-DD` : `{ date, timezone, slots: ["2026-12-02T09:00:00Z", ...] }`, débuts en UTC. `date` : d'aujourd'hui à 90 jours (`422` sinon). Limite : 60 requêtes par minute et par IP.
- `POST /public/{slug}/bookings` : crée un rendez-vous `pending_payment` retenu 10 minutes. `starts_at` est un instant UTC (`2026-12-02T09:30:00Z`) ; `operator` est facultatif pour l'instant.
  - `201` : `{ booking_id, status, starts_at, ends_at, hold_expires_at, service, deposit_xof, payment }`. `payment` vaut `null` tant que l'intégration de l'agrégateur n'est pas faite (lot 3) ; il portera alors le lien de paiement. Le jeton d'annulation n'est jamais renvoyé : il part dans le message de confirmation (lot 4).
  - `409` : le créneau vient d'être pris (ou chevauche un rendez-vous existant).
  - `422` : créneau hors horaires, hors du pas, passé ou sous le délai minimum de réservation ; ou données invalides.
  - `429` : 5 réservations par minute et par IP, 5 par 10 minutes et par numéro.
  - Le client ayant déjà ce numéro WhatsApp est réutilisé (le dernier nom saisi est conservé).

## Paiement (lot 3)

- `POST /public/{slug}/bookings` : `operator` (`wave`, `orange`, `mtn`, `moov`) est **obligatoire** quand le service a un acompte (`422` sinon). La réponse `201` ajoute `token` (jeton du rendez-vous, pour suivre le paiement, annuler ou reporter) et `payment: { amount_xof, checkout_url, instructions }`. Sans acompte : `status: "confirmed"`, `payment: null`, `hold_expires_at: null`. `502` si le fournisseur de paiement est indisponible (le créneau est libéré).
- `GET /public/bookings/{token}` : état du rendez-vous et du paiement (`status`, `payment_status`, service, professionnel, dates). Sert au suivi après la demande de paiement.
- `POST /public/bookings/{token}/payments` `{ operator }` : nouvel essai après un échec. `409` si un paiement est déjà en cours, ou si le créneau n'est plus retenu ; `502` si le fournisseur est indisponible.
- `POST /webhooks/payments/{provider}` : signature vérifiée avant tout traitement (`400` si fausse), `404` si le fournisseur est inconnu, `403` hors liste d'adresses autorisées (si configurée), `200` pour tout événement valide, doublon compris.
- `POST /dev/fake-payments/{ref}` `{ status: "succeeded" | "failed" }` : simulation, **absente** hors fournisseur `fake` et en production.
- Administration (comptes dont le numéro est dans `ADMIN_PHONES`, `403` sinon) : `GET /admin/payments?status=`, `POST /admin/payments/{id}/refunded`, `GET /admin/professionals`, `PATCH /admin/professionals/{id}` `{ status: "active" | "suspended" }` (la suspension révoque les jetons).

## Agenda du professionnel (lot 2)

- Transitions permises par `PATCH /bookings/{id}` : `pending_payment` ou `confirmed` → `cancelled_by_pro` ; `confirmed` → `completed` ou `no_show`, seulement une fois le rendez-vous commencé. Tout autre cas → `422`.
- Annuler libère le créneau tout de suite. Annulé par le professionnel, l'acompte payé passe `refund_due` (remboursement manuel). L'annulation des rappels arrive avec le lot 4.

## Messages d'erreur

Les messages (`message` et `errors`) sont en français et lisibles tels quels par l'utilisateur ; les traductions sont dans `backend/lang/fr/validation.php` (un test vérifie qu'aucune clé brute `validation.xxx` ne sort). Les identifiants de page réservés (`dashboard`, `api`, `login`…, liste dans `config/booking.php`) sont refusés à l'inscription et dans `PATCH /me`, car la page publique est servie à la racine (`/{slug}`).

## Règles

- Les créneaux sont renvoyés en UTC avec le fuseau du professionnel ; l'affichage se fait côté front.
- `POST /public/{slug}/bookings` est atomique : vérification de disponibilité, insertion, création du paiement.
- Les webhooks répondent `200` même pour un doublon déjà traité (idempotence), `400` si la signature est invalide.
