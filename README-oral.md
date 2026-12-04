# EventFlow — Explications techniques et oral (Ticket 3 : billet PDF + QR code asynchrone)

Ce document répond aux questions d'architecture, d'asynchrone et de résilience posées dans [`docs/tickets/03-billet-pdf-mail.md`](docs/tickets/03-billet-pdf-mail.md).

---

## 1. Trajet complet d'un message, de la requête HTTP jusqu'à la boîte mail

1. **Confirmation de l'inscription (API HTTP)**
   - Pour un événement gratuit, [`RegistrationProcessor`](api/src/State/RegistrationProcessor.php) crée la `Registration` en `confirmed` et génère immédiatement un UUID v4 unique (`TicketPdfGenerator::ensureTicketCode()`).
   - Pour un événement payant, [`StripeWebhookController`](api/src/Controller/StripeWebhookController.php) passe la `Registration` de `pending` à `confirmed` sur `checkout.session.completed` et génère le `ticketCode`.

2. **Dépôt asynchrone sur le bus (`TicketDispatcher`)**
   - [`TicketDispatcher::dispatch()`](api/src/Service/TicketDispatcher.php) dépose un message léger `App\Message\GenerateTicket($registrationId)` (uniquement l'ID entier, jamais l'entité complète) sur `MessageBusInterface`.
   - D'après [`api/config/packages/messenger.yaml`](api/config/packages/messenger.yaml), `App\Message\GenerateTicket` et `SendEmailMessage` sont routés vers le transport `async` (RabbitMQ). La requête HTTP répond **sans attendre** la génération du PDF ni l'envoi SMTP.

3. **Consommation par le `worker` (`GenerateTicketHandler`)**
   - Le conteneur `worker` (`php bin/console messenger:consume async`) lit le message dans RabbitMQ et appelle [`GenerateTicketHandler`](api/src/MessageHandler/GenerateTicketHandler.php).
   - Le handler recharge la `Registration`, vérifie qu'elle est `confirmed` et que `ticketSentAt` est encore `null` (idempotence anti-doublon).
   - [`TicketPdfGenerator::generate()`](api/src/Service/TicketPdfGenerator.php) encode le `ticketCode` en QR code SVG (`endroid/qr-code`), rend le template Twig `ticket/pdf.html.twig` et génère le PDF A4 (`dompdf/dompdf`).
   - `MailerInterface` envoie l'email avec la pièce jointe `billet-eventflow-{id}.pdf` vers Mailpit (`http://localhost:8025`), puis horodate `Registration::$ticketSentAt`.

---

## 2. Ce qui se passe quand chaque maillon tombe en panne

| Maillon coupé | Impact sur l'utilisateur / l'API | Mécanisme de reprise |
|---|---|---|
| **`worker` arrêté** (`docker compose stop worker`) | Les inscriptions et webhooks fonctionnent normalement. Les messages s'accumulent durablement dans la file `messages` de RabbitMQ (`http://localhost:15672`). Le participant peut déjà télécharger son PDF depuis le front (`GET /api/registrations/{id}/ticket`). | Dès que le worker redémarre, il dépile tous les messages en attente et envoie les mails sans perte. |
| **Serveur mail SMTP en panne** (`docker compose stop mailpit`) | `mailer->send()` échoue côté worker. Symfony Messenger applique `retry_strategy` (`max_retries: 3`, `delay: 2000` ms, `multiplier: 3` → 2 s, 6 s, 18 s). Après 3 échecs, le message passe dans `failure_transport: failed` (`doctrine://default?queue_name=failed`). | Une fois Mailpit relancé : `php bin/console messenger:failed:show` puis `messenger:failed:retry` envoie le billet. |
| **RabbitMQ en panne** (`docker compose stop rabbitmq`) | **Choix assumé : tolérance aux pannes (graceful degradation)** dans `TicketDispatcher`. L'exception Messenger est capturée et journalisée ; la transaction SQL d'inscription ou de webhook **n'est pas annulée** (l'utilisateur payé reste bien inscrit et peut télécharger son PDF via `/api/registrations/{id}/ticket`). | Dès le retour de RabbitMQ, la commande `php bin/console app:tickets:dispatch-pending` (`DispatchPendingTicketsCommand`) retrouve toutes les inscriptions `confirmed` avec `ticketSentAt IS NULL` et réinjecte leurs `GenerateTicket` dans la file `async`. |

### Sécurité & anti-doublon
- **Téléchargement direct** (`TicketDownloadController`) : vérifie `ROLE_USER`, puis que `$registration->getUser() === $user` (sinon HTTP `403`), et que la réservation est `confirmed` (sinon `400`).
- **Idempotence** : si un message est retraité après un incident réseau ou un double webhook, `GenerateTicketHandler` voit `null !== $registration->getTicketSentAt()` et s'arrête sans envoyer de second mail.
