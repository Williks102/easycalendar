# Décisions à prendre

À trancher avant ou pendant le lot concerné. Ne pas les décider seul dans le code : noter la décision ici une fois prise.

| # | Décision | Lot concerné | État | Choix retenu |
| --- | --- | --- | --- | --- |
| 1 | Agrégateur de paiement mobile money (opérateurs couverts, frais, webhooks, sandbox) | 3 | Ouverte | Infrastructure prête derrière `PaymentProvider` avec un simulateur ; reste à écrire le fournisseur réel (voir `PAYMENTS.md`) |
| 2 | Flux des fonds : compte de la plateforme puis reversement, ou paiement direct au professionnel | 3 | Ouverte | |
| 3 | Exigences réglementaires pour encaisser pour le compte de tiers | 3 | Ouverte | |
| 4 | Fournisseur WhatsApp Business (accès direct ou prestataire) et dépôt des modèles | 4 | Ouverte | Infrastructure prête derrière `WhatsAppProvider` (pilote « log » en développement) ; reste le fournisseur réel et le dépôt des six modèles (textes dans `NOTIFICATIONS.md`) |
| 5 | Fournisseur SMS (OTP et repli) | 1 et 4 | Ouverte | Repli prêt derrière `SmsProvider` (pilote « log ») ; l'envoi des codes OTP utilise encore `OtpSender` (journal de développement, refusé en production) |
| 6 | Base de données : PostgreSQL (recommandé) ou MySQL | 1 | Ouverte | En attendant, le code du lot 1 suppose PostgreSQL (`btree_gist`, contrainte d'exclusion, `CHECK` par expression régulière, `jsonb`). Choisir MySQL demandera de réécrire ces migrations et d'ajouter le verrou applicatif décrit dans `DATABASE.md`. |
| 7 | Secteur pilote (salons, cliniques, autre) | Pilote | Ouverte | |
| 8 | Nom de la marque et nom de domaine | 1 | Ouverte | « EasyCalendar » (nom du dépôt) sert de nom provisoire dans `APP_NAME` et les titres de page ; à remplacer une fois la marque choisie. |
| 9 | Tarification : montant de l'abonnement et taux de commission | Pilote | Ouverte | |
| 10 | Pas des créneaux par défaut (15 ou 30 minutes) et délai minimum de réservation | 2 | Ouverte | 30 min et 2 h proposés ; appliqués par défaut dans le code, réglables par `BOOKING_SLOT_STEP_MIN` et `BOOKING_MIN_NOTICE_HOURS` (pas encore par professionnel) |
| 11 | Politique d'annulation par défaut (24 h) | 2 | Ouverte | 24 h proposé |
| 12 | Conformité aux règles ivoiriennes de protection des données personnelles | 1 | Ouverte | |
