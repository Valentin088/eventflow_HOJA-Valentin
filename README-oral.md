# EventFlow — Guide complet d'architecture et d'oral (Tickets 0 à 4)

Ce document regroupe l'ensemble des explications techniques et des réponses aux questions d'oral demandées dans [`docs/tickets/README.md`](docs/tickets/README.md) et de [`01-inscription-jauge.md`](docs/tickets/01-inscription-jauge.md) à [`04-bonus.md`](docs/tickets/04-bonus.md).

## Sommaire
1. [Ticket 0 — Trajet d'une requête & chaîne mail asynchrone](#ticket-0--trajet-dune-requête--chaîne-mail-asynchrone)
2. [Ticket 1 — Inscription, concurrence SQL et jauge](#ticket-1--inscription-concurrence-sql-et-jauge)
3. [Ticket 2 — Paiement Stripe Checkout et webhook signé](#ticket-2--paiement-stripe-checkout-et-webhook-signé)
4. [Ticket 3 — Billet PDF + QR code asynchrone et résilience](#ticket-3--billet-pdf--qr-code-asynchrone-et-résilience)
5. [Ticket 4 (Option A, branche `ticket4`) — PWA de contrôle des billets](#ticket-4-option-a-branche-ticket4--pwa-de-contrôle-des-billets)
6. [Robustesse — Sonde `/health` et scénarios de panne à démontrer à l'oral](#robustesse--sonde-health-et-scénarios-de-panne-à-démontrer-à-loral)

---

## Ticket 0 — Trajet d'une requête & chaîne mail asynchrone

### Trajet complet d'une requête authentifiée
```text
Navigateur (Angular) ─▶ Proxy Angular (/api/*) ─▶ Firewall JWT (Symfony) ─▶ API Platform ─▶ Doctrine ORM ─▶ PostgreSQL
```
1. **Navigateur (Angular)** : [`authInterceptor`](front/src/app/core/auth.interceptor.ts) ajoute `Authorization: Bearer <token>` sur chaque appel `/api/*` (hors `/api/login`) et renvoie vers `/login` sur `401`.
2. **Proxy Angular (`front/proxy.conf.js`)** : en dev, relaie `/api/*` vers `API_URL` (`http://api:8000` dans Docker) sans CORS.
3. **Firewall JWT (`api/config/packages/security.yaml` & `lexik_jwt_authentication.yaml`)** : `/api/login` délivre un JWT RSA (`token_ttl: 3600`). Le firewall `api` (`stateless: true`, `jwt: ~`) vérifie le token et charge l'utilisateur (`email`).
4. **API Platform (`api/src/Entity/Event.php`)** : contrôle `security` (`ROLE_USER` / `ROLE_ADMIN`), valide et exécute l'opération.
5. **Doctrine ORM** : exécute les requêtes SQL sur PostgreSQL 16 (ou SQLite sur la branche `sqlite`) et retourne du JSON-LD.

### Panne du worker lors de `app:mail:test` (`docker compose stop worker`)
- `SendEmailMessage` étant routé vers `async` (`api/config/packages/messenger.yaml`), `app:mail:test` réussit immédiatement même sans worker.
- Le message patiente dans la file `messages` de RabbitMQ (`http://localhost:15672`) et n'apparaît pas encore dans Mailpit (`http://localhost:8025`).
- Au redémarrage du worker (`messenger:consume async`), tous les messages en attente sont consommés et livrés dans Mailpit.

---

## Ticket 1 — Inscription, concurrence SQL et jauge

### Que se passe-t-il, requête SQL par requête SQL, quand deux personnes cliquent sur la dernière place ?
Implémentation : [`api/src/State/RegistrationProcessor.php`](api/src/State/RegistrationProcessor.php) et [`api/src/Entity/Registration.php`](api/src/Entity/Registration.php).

1. **A et B ouvrent chacune une transaction** (`BEGIN;`).
2. **Verrou pessimiste (`LockMode::PESSIMISTIC_WRITE`)** : A exécute `SELECT ... FROM event WHERE id = ? FOR UPDATE` et acquiert un verrou exclusif sur la ligne de l'événement. B exécute la même requête et reste **bloquée par PostgreSQL** jusqu'au `COMMIT` de A.
3. **A vérifie et valide** :
   - Unicité : `SELECT COUNT(*) FROM registration WHERE user_id = ? AND event_id = ?;`
   - Jauge (`countActiveForEvent`) : `SELECT COUNT(*) FROM registration WHERE event_id = ? AND statut = ...` (confirmées + `pending` à partir du ticket 2).
   - Il reste 1 place : A exécute `UPDATE event SET places_restantes = 0 WHERE id = ?`, puis `INSERT INTO registration ...`, puis `COMMIT;` (libération du verrou).
4. **B se débloque après le `COMMIT` de A** : son `SELECT COUNT(*)` lit la nouvelle réalité (`inscrits >= capacity`), lève `BadRequestHttpException`, exécute `ROLLBACK;` et retourne **HTTP `400`**.
5. **Protection doublon en base** : la contrainte `#[ORM\UniqueConstraint(name: 'unique_user_event', columns: ['user_id', 'event_id'])]` empêche toute double inscription au niveau SQL.

### Calcul par `COUNT` vs compteur stocké (`placesRestantes`) & cas SQLite
- **Approche hybride** : `Event::$placesRestantes` permet une lecture rapide (`GET /api/events`), tandis que l'admission dans `RegistrationProcessor` s'appuie sur `countActiveForEvent()` sous verrou pessimiste, puis met à jour `placesRestantes` dans la même transaction (`RegistrationProcessor` et `RegistrationDeleteProcessor`).
- **SQLite** : ne supporte pas `SELECT ... FOR UPDATE`, mais sérialise toutes les écritures sur le fichier DB, garantissant également l'absence de surréservation.
- **Démonstration CLI** : `docker compose exec api php bin/console app:demo:concurrency` (`ConcurrencyDemoCommand`).

---

## Ticket 2 — Paiement Stripe Checkout et webhook signé

### Trajet complet d'un paiement (qui appelle qui et dans quel ordre)
1. **Front → API** (`POST /api/registrations`) : sous verrou pessimiste, [`RegistrationProcessor`](api/src/State/RegistrationProcessor.php) réserve la place (`statut = 'pending'`, incluse dans la jauge).
2. **API → Stripe** : [`StripePaymentGateway`](api/src/Payment/StripePaymentGateway.php) crée une session Checkout (`unit_amount`, `currency: eur`, `metadata.registration_id`, `expires_at = time() + 1800`, `success_url`, `cancel_url`) et stocke `stripeSessionId` + `checkoutUrl`.
3. **Navigateur → Stripe Checkout → Front** : l'utilisateur paie (`4242 4242 4242 4242`), puis revient sur `/events?payment=success&session_id=...` (information visuelle uniquement, aucune validation en base).
4. **Stripe → Webhook API** (`POST /api/webhooks/stripe`) : appel serveur-à-serveur relayé en local par `stripe listen` vers [`StripeWebhookController`](api/src/Controller/StripeWebhookController.php), qui valide la signature, vérifie `ProcessedStripeEvent` et passe la réservation à `confirmed`.

### Pourquoi le webhook plutôt que le navigateur, et à quoi sert la signature ?
- **Webhook vs navigateur** : la redirection `success_url` peut être forgée par un utilisateur dans son navigateur sans payer, ou perdue si l'onglet est fermé avant le retour. Seul le webhook serveur-à-serveur prouve le paiement encaissé.
- **Signature `Stripe-Signature`** : `/api/webhooks/stripe` étant `PUBLIC_ACCESS` (Stripe n'a pas de JWT), `Webhook::constructEvent()` vérifie le HMAC SHA-256 signé avec `STRIPE_WEBHOOK_SECRET` (`whsec_...`) et rejette toute requête forgée/modifiée en **HTTP `400`**.

### Robustesse
- **Idempotence** : `ProcessedStripeEvent` mémorise chaque `event.id` Stripe déjà traité (rejeu → `200 {"status": "already_processed"}`).
- **Stripe injoignable** : `PaymentGatewayException` déclenche `releaseFailedPendingRegistration()` (suppression du `pending` + libération de la place) et renvoie **HTTP `503`**.
- **Expiration (TTL 30 min)** : `expires_at = time() + 1800` + traitement du webhook `checkout.session.expired` + commande [`app:registrations:expire-pending --ttl-minutes=30`](api/src/Command/ExpirePendingRegistrationsCommand.php).

---

## Ticket 3 — Billet PDF + QR code asynchrone et résilience

### Trajet complet d'un message (HTTP → boîte mail)
1. À la confirmation d'inscription (gratuite dans `RegistrationProcessor` ou payée dans `StripeWebhookController`), un UUID v4 unique (`ticketCode`) est attribué.
2. [`TicketDispatcher`](api/src/Service/TicketDispatcher.php) dépose `App\Message\GenerateTicket($registrationId)` vers le transport `async` (RabbitMQ) défini dans [`api/config/packages/messenger.yaml`](api/config/packages/messenger.yaml) : la requête HTTP répond sans attendre le PDF ni le mail.
3. Le service `worker` (`messenger:consume async`) exécute [`GenerateTicketHandler`](api/src/MessageHandler/GenerateTicketHandler.php) : vérification d'idempotence (`ticketSentAt === null`), génération QR SVG (`endroid/qr-code`) + PDF A4 Twig (`dompdf/dompdf` via `TicketPdfGenerator`), envoi par mail (`MailerInterface` → Mailpit) puis mise à jour de `ticketSentAt`.

### Comportement en cas de panne de chaque maillon
- **`worker` coupé (`docker compose stop worker`)** : les messages s'accumulent dans RabbitMQ (`http://localhost:15672`) et sont tous traités dès le redémarrage du worker. Le téléchargement direct reste disponible (`GET /api/registrations/{id}/ticket`, `403` pour autrui).
- **Mailpit/SMTP coupé (`docker compose stop mailpit`)** : Messenger réessaie 3 fois (`delay: 2000`, `multiplier: 3`), puis déplace le message en base dans `failed` (`doctrine://default?queue_name=failed`). Au redémarrage, `php bin/console messenger:failed:retry` envoie le billet.
- **RabbitMQ coupé (`docker compose stop rabbitmq`)** : choix de **tolérance aux pannes** dans `TicketDispatcher` — l'erreur est loguée sans annuler l'inscription ni le paiement ; le PDF reste téléchargeable depuis le front, et `php bin/console app:tickets:dispatch-pending` (`DispatchPendingTicketsCommand`) rattrape les billets confirmés avec `ticketSentAt IS NULL`.
- **Anti-doublon** : `GenerateTicketHandler` ignore tout message dont `ticketSentAt` est déjà renseigné.

---

## Ticket 4 (Option A, branche `ticket4`) — PWA de contrôle des billets

- **PWA & sécurité d'accès** : `@angular/pwa` (`manifest.webmanifest`, `ngsw-config.json`, `provideServiceWorker` dans `app.config.ts`) rend l'application installable ; route `/scan` lazy-loadée protégée par `scannerGuard` (`isScanner()`) côté front et `#[IsGranted('ROLE_SCANNER')]` côté API (`role_hierarchy` inclut `ROLE_SCANNER` dans `ROLE_ADMIN`, compte démo `scanner@eventflow.test`).
- **Caméra QR & HTTPS** : `TicketScanner` lit le flux vidéo via `getUserMedia` + `jsqr` (avec repli manuel UUID). Les navigateurs exigent **HTTPS** pour `getUserMedia`, sauf sur `localhost` (utiliser un tunnel HTTPS pour tester sur téléphone).
- **Validation atomique (`POST /api/tickets/scan`)** : `TicketScanController` pose `LockMode::PESSIMISTIC_WRITE` sur `Registration` afin que deux scanners simultanés soient sérialisés : `200 valid` (1er scan), `409 already_used` avec `scannedAt` du 1er scan, `404 unknown`, ou `400 invalid` si `pending`.
- **Mode hors-ligne** : sans réseau (`!navigator.onLine` ou statut HTTP `0`), les scans horodatés sont stockés dans `localStorage` (`eventflow.offlineScans`) puis resynchronisés séquentiellement au retour du réseau avec conservation du `scannedAt` d'origine.

---

## Robustesse — Sonde `/health` et scénarios de panne à démontrer à l'oral

### 1. Sonde `GET /health` ([`HealthController`](api/src/Controller/HealthController.php) & [`HealthCheckService`](api/src/Service/HealthCheckService.php))
- **Critiques (conditionnent `200` vs `503`)** :
  - `database` : exécute `SELECT 1` via Doctrine DBAL (`PostgreSQL` ou `SQLite`).
  - `rabbitmq` : si `MESSENGER_TRANSPORT_DSN` utilise `amqp://` ou `amqps://`, teste la connexion TCP vers `host:port` (timeout `1.5s`). En local/CI sans AMQP (`doctrine://`, `in-memory://`), retourne `skipped`.
- **Informatifs (n'empêchent pas `200`)** :
  - `mailer` : teste la joignabilité TCP SMTP si `MAILER_DSN` est en `smtp://` (`ok` ou `degraded`).
  - `stripe` : vérifie la présence de `STRIPE_SECRET_KEY` et `STRIPE_WEBHOOK_SECRET` (`configured` ou `not_configured`), sans appeler l'API Stripe externe à chaque healthcheck.

```bash
curl -i http://localhost:8000/health
```

### 2. Scénarios de panne et commandes de démonstration

| Service coupé | Simulation | Effet attendu | Rétablissement |
|---|---|---|---|
| **RabbitMQ** | `docker compose stop rabbitmq` | `GET /health` passe immédiatement en **HTTP `503`** (`checks.rabbitmq.status: "error"`). L'inscription gratuite reste validée grâce à `TicketDispatcher` (l'erreur est loguée sans annuler l'inscription) et le PDF reste téléchargeable depuis le front. | `docker compose start rabbitmq`<br>`docker compose exec api php bin/console app:tickets:dispatch-pending` |
| **Worker Messenger** | `docker compose stop worker` | `GET /health` reste `200`. Les inscriptions répondent instantanément ; les messages `GenerateTicket` s'accumulent dans RabbitMQ (`http://localhost:15672`). | `docker compose start worker` (tous les billets en file sont envoyés vers Mailpit). |
| **Mailpit (SMTP)** | `docker compose stop mailpit` | `GET /health` reste `200` avec `checks.mailer.status: "degraded"`. Le worker réessaie 3 fois (`2s → 6s → 18s`) puis dépose le message dans la file `failed`. | `docker compose start mailpit`<br>`docker compose exec api php bin/console messenger:failed:show`<br>`docker compose exec api php bin/console messenger:failed:retry --force` |
| **Stripe API** | Clé `STRIPE_SECRET_KEY` vide/invalide ou coupure réseau | À l'inscription payante, `RegistrationProcessor` attrape `PaymentGatewayException`, supprime la réservation `pending`, libère la place sur l'événement et renvoie **HTTP `503`** lisible côté front. | Rétablir la clé de test dans `api/.env.local` puis réessayer l'inscription. |
| **Abandon de paiement** | Fermer Stripe Checkout sans payer | La place est libérée soit automatiquement via le webhook `checkout.session.expired` (TTL `30 min`), soit par la commande de nettoyage. | `docker compose exec api php bin/console app:registrations:expire-pending --ttl-minutes=30` |
