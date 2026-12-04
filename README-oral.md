# EventFlow — Explications techniques et oral (Ticket 2 : paiement Stripe et webhook)

Ce document répond aux questions d'architecture, de sécurité et d'oral posées dans [`docs/tickets/02-paiement-stripe.md`](docs/tickets/02-paiement-stripe.md).

---

## 1. Trajet complet d'un paiement (qui appelle qui et dans quel ordre)

1. **Navigateur (Angular) → API (`RegistrationProcessor`)**
   - L'utilisateur clique sur s'inscrire pour un événement payant (`price > 0`, en centimes). Angular appelle `POST /api/registrations`.
   - Dans une transaction verrouillée (`LockMode::PESSIMISTIC_WRITE` sur `Event`), [`RegistrationProcessor`](api/src/State/RegistrationProcessor.php) vérifie la jauge (confirmées **+ en attente**), décrémente `placesRestantes` et enregistre la `Registration` avec `statut = 'pending'`.

2. **API → Stripe (`StripePaymentGateway`)**
   - Hors transaction SQL, `RegistrationProcessor` appelle `PaymentGatewayInterface::createCheckoutSession()`.
   - [`StripePaymentGateway`](api/src/Payment/StripePaymentGateway.php) appelle `StripeClient->checkout->sessions->create(...)` avec :
     - `unit_amount = $event->getPrice()`, `currency = 'eur'`
     - `client_reference_id` et `metadata.registration_id`
     - `expires_at = time() + 1800` (30 minutes)
     - `success_url` et `cancel_url` basés sur `FRONT_URL`
   - L'API sauvegarde `stripeSessionId` et `checkoutUrl` puis renvoie HTTP `201` au front.

3. **Navigateur → Stripe Checkout → Retour front**
   - Angular redirige le navigateur vers `checkoutUrl`.
   - L'utilisateur paie avec la carte de test (`4242 4242 4242 4242`), puis Stripe le redirige vers `/events?payment=success&session_id={CHECKOUT_SESSION_ID}` (ou `cancel_url` en cas d'annulation).
   - Ce retour navigateur n'affiche qu'un bandeau d'information : **il ne modifie jamais le statut en base**.

4. **Stripe → Webhook API (`StripeWebhookController`)**
   - De manière indépendante, Stripe appelle `POST /api/webhooks/stripe` avec l'événement `checkout.session.completed` et l'en-tête `Stripe-Signature` (en local, le conteneur `stripe listen` relaie vers `http://api:8000/api/webhooks/stripe`).
   - [`StripeWebhookController`](api/src/Controller/StripeWebhookController.php) vérifie la signature, vérifie l'idempotence dans `ProcessedStripeEvent`, puis passe la `Registration` de `pending` à `confirmed`.

```text
Front ──POST /api/registrations──▶ API (pending + place réservée) ──▶ Stripe API (Checkout Session)
  │                                                                        │
  └─────────────── redirection checkoutUrl (navigateur) ───────────────────┘
                                                                           │
Stripe serveurs ──POST /api/webhooks/stripe (Stripe-Signature)────────────▶ API (pending → confirmed)
```

---

## 2. Pourquoi faire confiance au webhook plutôt qu'au navigateur (`success_url`) ?

- **Le navigateur n'est pas fiable côté sécurité** : un utilisateur malveillant peut visiter directement `/events?payment=success` dans sa barre d'adresse sans jamais payer.
- **Le navigateur peut être interrompu** : si l'utilisateur ferme son onglet, perd le réseau mobile juste après le débit bancaire ou bloque les redirections, `success_url` n'est jamais appelé alors que le paiement a réussi.
- Le webhook est un appel **serveur-à-serveur** signé directement par Stripe après validation réelle du paiement, avec réessais automatiques de Stripe en cas d'indisponibilité temporaire.

---

## 3. À quoi sert la signature (`Stripe-Signature`) et comment la route est protégée ?

- Comme Stripe ne possède pas de JWT utilisateur EventFlow, la route `POST /api/webhooks/stripe` est déclarée `PUBLIC_ACCESS` dans `api/config/packages/security.yaml`.
- Pour éviter qu'un tiers forge une fausse requête HTTP `checkout.session.completed`, Stripe signe chaque envoi avec `STRIPE_WEBHOOK_SECRET` (`whsec_...`) : l'en-tête `Stripe-Signature` contient un timestamp et un HMAC SHA-256 du corps brut (`$request->getContent()`).
- `Webhook::constructEvent()` vérifie cette signature cryptographique (et rejette les webhooks trop anciens). Toute requête forgée ou altérée lève `InvalidWebhookSignatureException` et reçoit **HTTP `400`**.

---

## 4. Robustesse : idempotence, panne Stripe et expiration des places

- **Idempotence** : chaque `event.id` Stripe validé est persisté dans l'entité `ProcessedStripeEvent`. Un rejeu (`stripe events resend` ou double envoi Stripe) renvoie `200 {"status": "already_processed"}` sans refaire la transition.
- **Stripe injoignable** : si `createCheckoutSession()` échoue (`PaymentGatewayException`), `RegistrationProcessor::releaseFailedPendingRegistration()` supprime immédiatement l'inscription `pending`, libère la place sur `Event` sous verrou pessimiste, et renvoie **HTTP `503`** avec un message explicite au lieu d'une erreur `500`.
- **Paiement abandonné (TTL = 30 min)** :
  - Stripe expire la session au bout de `1800` secondes (`expires_at`) et envoie `checkout.session.expired`, traité par `handleCheckoutExpired()` pour supprimer le `pending` et libérer la place.
  - En complément, la commande planifiable [`app:registrations:expire-pending`](api/src/Command/ExpirePendingRegistrationsCommand.php) (`--ttl-minutes=30` par défaut) nettoie les réservations `pending` expirées et recalcule `placesRestantes` même si aucun webhook d'expiration n'est reçu. Ce délai de 30 minutes correspond à la durée standard d'une session Checkout tout en évitant de bloquer inutilement les places d'un événement.
