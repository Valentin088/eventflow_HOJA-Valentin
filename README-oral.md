# EventFlow — Explications techniques et oral (Ticket 4 : Option A — PWA de contrôle des billets)

Ce document détaille les choix techniques, la sécurité et la résilience de l'**Option A** de [`docs/tickets/04-bonus.md`](docs/tickets/04-bonus.md).

---

## 1. PWA installable et contrôle d'accès dédié (`ROLE_SCANNER`)

- **PWA Angular** (`@angular/pwa` + `@angular/service-worker`) :
  - Manifest [`front/public/manifest.webmanifest`](front/public/manifest.webmanifest), configuration de cache [`front/ngsw-config.json`](front/ngsw-config.json), icônes dans `front/public/icons/` et enregistrement du Service Worker via `provideServiceWorker` dans [`front/src/app/app.config.ts`](front/src/app/app.config.ts).
  - En build de production (`ng build`), l'application est installable sur mobile/desktop et conserve son shell applicatif disponible même sur un réseau instable.
- **Accès restreint** :
  - Côté API (`api/config/packages/security.yaml`), `role_hierarchy` donne `ROLE_SCANNER` (et `ROLE_USER`) à `ROLE_ADMIN`. Le seed (`app:seed`) crée le compte démo `scanner@eventflow.test` (`password`).
  - L'endpoint `POST /api/tickets/scan` exige `#[IsGranted('ROLE_SCANNER')]` (un `ROLE_USER` classique reçoit HTTP `403`).
  - Côté front, la route `/scan` est chargée en lazy-loading (`ticket-scanner` chunk séparé pour garder le bundle initial sous 500 kB) et protégée par [`scannerGuard`](front/src/app/core/scanner.guard.ts).

---

## 2. Lecture QR caméra & contrainte HTTPS

- Dans [`front/src/app/scanner/ticket-scanner.ts`](front/src/app/scanner/ticket-scanner.ts), la caméra arrière est ouverte via `navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })`.
- Les images vidéo sont analysées en continu dans un `<canvas>` via `requestAnimationFrame` et décodées localement par `jsqr` (avec saisie manuelle UUID en secours).
- **Pourquoi HTTPS est requis sur téléphone ?** Les navigateurs bloquent `navigator.mediaDevices.getUserMedia` en contexte non sécurisé (`HTTP`), sauf sur `http://localhost`. Pour tester sur un smartphone physique, il faut passer par HTTPS (certificat local ou tunnel type `cloudflared` / `ngrok`).

---

## 3. Validation atomique anti-double-scan (`POST /api/tickets/scan`)

Le contrôleur [`TicketScanController`](api/src/Controller/TicketScanController.php) garantit qu'un billet ne peut être validé **qu'une seule fois**, même si deux bénévoles scannent le même QR code à la milliseconde près :

1. Recherche par `ticketCode` : si aucun enregistrement ne correspond → **HTTP `404` (`unknown`)**.
2. Ouverture d'une transaction SQL et acquisition d'un **verrou pessimiste** sur la ligne `Registration` :
   ```php
   $locked = $this->em->find(Registration::class, $registrationId, LockMode::PESSIMISTIC_WRITE);
   ```
   Si deux scanners envoient le même `ticketCode` en parallèle, le second reste bloqué par PostgreSQL sur `SELECT ... FOR UPDATE` jusqu'au `COMMIT` du premier.
3. Contrôles sous verrou :
   - Statut différent de `confirmed` (ex. `pending` non payé) → **HTTP `400` (`invalid`)**.
   - `scannedAt !== null` → **HTTP `409` (`already_used`)** avec l'horodatage exact du premier scan.
   - Sinon, enregistrement de `scannedAt` + `COMMIT` → **HTTP `200` (`valid`)** avec le titre de l'événement et l'email du participant.

---

## 4. Mode hors-ligne et resynchronisation (bonus du bonus)

- Lorsqu'un bénévole se trouve sans réseau (`!navigator.onLine` ou requête HTTP échouée avec `status === 0`), [`TicketScanner`](front/src/app/scanner/ticket-scanner.ts) mémorise le scan (`ticketCode` + horodatage ISO `scannedAt` capturé au moment du scan) dans `localStorage` (`eventflow.offlineScans`) et affiche un état `queued_offline`.
- Dès le retour du réseau (`window` `online` ou clic sur « Synchroniser maintenant »), `syncOfflineQueue()` rejoue les scans **séquentiellement** vers `POST /api/tickets/scan`.
- Le backend accepte et conserve le `scannedAt` transmis par le client (après validation qu'il ne s'agit pas d'une date future) afin que l'horodatage du passage réel à l'entrée soit fidèlement enregistré.
