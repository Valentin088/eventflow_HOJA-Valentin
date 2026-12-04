---
name: eventflow-async-tickets
description: >-
  Implement and verify asynchronous PDF ticket generation with QR codes and email
  delivery via Symfony Messenger, RabbitMQ, and Mailpit (Ticket 3). Use when
  working on GenerateTicket messages, PDF/QR rendering, ticket download endpoints,
  idempotency, failure recovery, or Messenger/Mailer PHPUnit tests.
---

# EventFlow Async PDF Tickets & Email (Ticket 3)

Reference spec: [03-billet-pdf-mail.md](../../../docs/tickets/03-billet-pdf-mail.md).

## Architecture & Packages

- Suggested packages (`docker compose exec api composer require ...`):
  - `dompdf/dompdf` (Twig template -> PDF)
  - `endroid/qr-code` (QR code image/data URI)
  - `symfony/uid` (UUID v4/v7 for unguessable ticket identifier)
- **Unique Ticket Identifier**: Generate an unguessable identifier (UUID) when a registration is confirmed (immediately for free events, or inside the Stripe webhook for paid events).
- **Async Message**:
  - Create `App\Message\GenerateTicket` carrying only scalar IDs (e.g., `registrationId`), **not** full Doctrine entities.
  - Route `App\Message\GenerateTicket: async` in `api/config/packages/messenger.yaml`.
  - Implement `#[AsMessageHandler]` to render the Twig PDF (event title, date, location, participant email, QR code containing the ticket ID) and send the email with the PDF attached via `MailerInterface`.
- **Idempotency**: Ensure retrying the message or receiving duplicate confirmation events does not create a second ticket code or send duplicate tickets inconsistently.
- **Authenticated Download**: Expose an endpoint for the front to download a user's PDF ticket and return `403` if another user requests it.

## Worker & Resilience Testing

After modifying any message or handler, always restart the worker:
```bash
docker compose restart worker
```

Verify all three failure scenarios before considering Ticket 3 complete:
1. **Worker stopped**: `docker compose stop worker` -> registration succeeds, message queues in RabbitMQ (`http://localhost:15672`), `docker compose start worker` processes the backlog.
2. **Mailpit down**: `docker compose stop mailpit` -> worker retries per `retry_strategy` in `messenger.yaml`, moves message to `failed` transport; restart Mailpit and run `docker compose exec api php bin/console messenger:failed:retry --force`.
3. **RabbitMQ down**: `docker compose stop rabbitmq` -> verify and document the chosen fallback/error behavior when dispatching.

## Required PHPUnit Verification

- Confirming an event registration dispatches `GenerateTicket` to the `async` transport (`in-memory://` in `when@test` in `messenger.yaml`).
- Invoking the `GenerateTicket` handler directly produces a non-empty PDF and sends 1 email with 1 PDF attachment (`assertEmailCount`, `assertEmailAttachmentCount`).
- Downloading another user's ticket returns `403`.
