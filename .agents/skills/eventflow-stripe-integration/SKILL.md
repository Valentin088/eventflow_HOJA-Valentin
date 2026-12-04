---
name: eventflow-stripe-integration
description: >-
  Implement, test, and troubleshoot Stripe Checkout payments and signed webhooks
  for EventFlow (Ticket 2). Use when adding event pricing, pending registrations,
  PaymentGateway abstraction, /api/webhooks/stripe handling, idempotency, abandoned
  payment expiration, or PHPUnit webhook tests.
---

# EventFlow Stripe Integration (Ticket 2)

Reference spec: [02-paiement-stripe.md](../../../docs/tickets/02-paiement-stripe.md).

## Security & Secrets Rules

- **Test mode only** (`sk_test_...`, test card `4242 4242 4242 4242`).
- **Never commit secrets**:
  - Put `STRIPE_SECRET_KEY=sk_test_...` and `STRIPE_WEBHOOK_SECRET=whsec_...` in `api/.env.local` (gitignored).
  - Put `STRIPE_API_KEY=sk_test_...` in root `.env` (gitignored) for the `stripe` Docker Compose profile.
  - Keep non-secret config like `FRONT_URL` in `api/.env`.

## Architecture Checklist

1. **Event Pricing**:
   - Add `price` in cents (nullable or `0` for free events) on `Event` + Doctrine migration.
   - Free events confirm immediately (`confirmed`) without creating a Stripe session.
   - Paid events create a `pending` registration (which **counts toward capacity** under the pessimistic lock) and return the Stripe Checkout URL.
2. **Gateway Abstraction**:
   - Hide Stripe SDK calls (`stripe/stripe-php`) behind a `PaymentGateway` interface in `api/src/Payment/` so tests can mock/stub it and failures are handled cleanly.
   - If Stripe is unreachable or misconfigured, catch the gateway exception and return a user-friendly error (never an unhandled 500).
3. **Webhook Endpoint (`POST /api/webhooks/stripe`)**:
   - Mark `^/api/webhooks/stripe$` as `PUBLIC_ACCESS` in `api/config/packages/security.yaml` (no JWT).
   - Verify the `Stripe-Signature` header using `STRIPE_WEBHOOK_SECRET`; return `400` on invalid or tampered payloads.
   - **Idempotency**: Persist processed Stripe event IDs (`event.id`) and ignore duplicates cleanly.
   - **State transition**: Confirm registration (`confirmed`) **only** from `checkout.session.completed` webhook, never from the browser redirect to `success_url`.
   - Keep the webhook fast: dispatch ticket PDF + email generation asynchronously (Ticket 3).
4. **Abandoned Payment Cleanup**:
   - Release capacity for registrations stuck in `pending` beyond the Checkout expiration window (e.g., scheduled console command or `checkout.session.expired` webhook + TTL cleanup command).

## Local Webhook Testing with Docker

1. Install SDK: `docker compose exec api composer require stripe/stripe-php`
2. Start Stripe listener: `docker compose --profile stripe up -d stripe`
3. Read `whsec_...` from `docker compose logs stripe` and copy it into `api/.env.local` as `STRIPE_WEBHOOK_SECRET`.
4. Trigger / resend events:
   ```bash
   docker compose exec stripe stripe trigger checkout.session.completed
   docker compose exec stripe stripe events resend <evt_id>
   ```

## Required PHPUnit Verification

- Invalid `Stripe-Signature` on `POST /api/webhooks/stripe` -> `400`.
- Valid locally signed `checkout.session.completed` payload (compute HMAC-SHA256 `t=<ts>,v1=<sig>` in the test without calling Stripe API) -> registration transitions to `confirmed`.
- Replaying the same Stripe event ID is idempotent (no duplicate processing).
