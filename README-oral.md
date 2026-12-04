# EventFlow — Explications techniques et oral (Ticket 0 : prise en main)

Ce document répond aux points d'architecture et de robustesse demandés à la fin du **Ticket 0** (`docs/tickets/README.md`).

---

## 1. Trajet complet d'une requête authentifiée

```text
Navigateur (Angular) ─▶ Proxy Angular (/api/*) ─▶ Firewall JWT (Symfony) ─▶ API Platform ─▶ Doctrine ORM ─▶ PostgreSQL
```

1. **Navigateur (Angular)**
   - Les services Angular appellent des chemins relatifs `/api/...` (ex. `GET /api/events`).
   - L'intercepteur HTTP ([`front/src/app/core/auth.interceptor.ts`](front/src/app/core/auth.interceptor.ts)) lit le JWT dans `AuthService` et ajoute l'en-tête `Authorization: Bearer <token>` sur chaque appel `/api/*` (sauf `/api/login`).
   - Si l'API répond `401 Unauthorized`, l'intercepteur déconnecte l'utilisateur (`auth.logout()`) et redirige vers `/login`.

2. **Proxy Angular de développement (`front/proxy.conf.js`)**
   - En développement, le serveur Angular (`localhost:4200`) intercepte toutes les requêtes `/api` et les relaie côté serveur vers `API_URL` (`http://api:8000` dans Docker via `compose.yaml`).
   - Le navigateur communique toujours avec la même origine (`http://localhost:4200`), ce qui évite les erreurs CORS.

3. **Firewall JWT (`api/config/packages/security.yaml` & `lexik_jwt_authentication.yaml`)**
   - Le firewall `login` (`^/api/login$`) authentifie `email` + `password` en stateless et génère un JWT signé via la clé privée RSA (`JWT_SECRET_KEY` + `JWT_PASSPHRASE`), valable `3600` secondes.
   - Le firewall `api` (`^/api`, `stateless: true`, `jwt: ~`) vérifie la signature du Bearer token avec `JWT_PUBLIC_KEY` et recharge l'entité `User` via `app_user_provider` (propriété `email`).
   - Seules les routes explicitement listées dans `access_control` (`/api/login`, `/api/docs`) sont publiques.

4. **API Platform (`api/src/Entity/Event.php`)**
   - Vérifie l'expression `security` de l'opération ciblée (`is_granted('ROLE_USER')` en lecture, `is_granted('ROLE_ADMIN')` en création/modification/suppression).
   - Désérialise le payload, exécute la validation (`#[Assert\NotBlank]`, etc.) et délègue aux providers/processors Doctrine.

5. **Doctrine ORM & Base de données**
   - Doctrine traduit l'opération en requête SQL paramétrée vers **PostgreSQL 16** (ou SQLite sur la branche `sqlite`), puis API Platform sérialise le résultat en JSON-LD (`application/ld+json`).

---

## 2. Chaîne mail asynchrone et simulation de panne (`app:mail:test`)

Dans [`api/config/packages/messenger.yaml`](api/config/packages/messenger.yaml) :
- `Symfony\Component\Mailer\Messenger\SendEmailMessage` est routé vers le transport `async` (`MESSENGER_TRANSPORT_DSN`, RabbitMQ en Docker).
- La stratégie de réessai est configurée avec `max_retries: 3`, `delay: 2000` ms, `multiplier: 3`, et `failure_transport: failed` (`doctrine://default?queue_name=failed`).

### Que se passe-t-il si on arrête le `worker` (`docker compose stop worker`) ?
1. La commande `php bin/console app:mail:test moi@test.fr` réussit **immédiatement** : l'API dépose le message dans RabbitMQ sans tenter de contacter Mailpit directement.
2. **Où est le mail ?** Aucun mail n'apparaît dans Mailpit (`http://localhost:8025`), car le message attend dans la file `messages` de RabbitMQ (visible dans l'interface de gestion `http://localhost:15672`).
3. **Au redémarrage du worker (`docker compose start worker`)** : le consommateur `messenger:consume async` récupère immédiatement les messages en attente dans RabbitMQ et envoie le mail vers Mailpit, sans aucune perte.
