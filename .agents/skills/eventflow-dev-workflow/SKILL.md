---
name: eventflow-dev-workflow
description: >-
  Run, debug, migrate, seed, and validate the EventFlow Docker stack (Symfony API,
  Angular front, PostgreSQL, RabbitMQ, Mailpit, Stripe CLI) and reproduce CI checks
  locally. Use when starting services, running commands in containers, inspecting
  async queues or emails, or verifying changes before pushing.
---

# EventFlow Development Workflow

EventFlow runs completely inside Docker containers (`compose.yaml`). PHP, Composer,
Node, and PostgreSQL do not need to be installed on the host.

## Quick Commands (`Makefile` vs `docker compose`)

Use `make <target>` from WSL / Git Bash, or the equivalent `docker compose` command
directly from PowerShell.

| Task | `Makefile` | Direct `docker compose` |
|---|---|---|
| Start stack and wait | `make up` | `docker compose up -d --wait` |
| Tail service logs | `make logs s=worker` | `docker compose logs -f --tail 100 worker` |
| API unit/functional tests | `make test-api` | `docker compose exec api php bin/phpunit` |
| Front unit tests (Vitest) | `make test-front` | `docker compose exec front npm test -- --watch=false` |
| Full local CI check | `make ci` | See **Local CI Parity** below |
| Fix PHP & Front formatting | `make fix` | `docker compose exec api vendor/bin/php-cs-fixer fix` and `docker compose exec front npx prettier --write src` |
| Restart worker after handler edit | `make worker-restart` | `docker compose restart worker` |
| Test async mail chain | `make mail-test` | `docker compose exec api php bin/console app:mail:test` |
| Inspect/retry failed Messenger jobs | `make failed` / `make failed-retry` | `docker compose exec api php bin/console messenger:failed:show` |
| Reset everything (clean DB) | `make reset` | `docker compose down -v && docker compose up -d --wait` |

## Local Service URLs

- Front (Angular 22): `http://localhost:4200` (proxies `/api/*` to `api:8000`)
- API + Swagger UI: `http://localhost:8000/api/docs`
- Mailpit UI / API: `http://localhost:8025` / `http://localhost:8025/api/v1/messages`
- RabbitMQ Management: `http://localhost:15672` (`guest` / `guest`)
- Demo accounts (seeded by `app:seed`): `user@eventflow.test` and `admin@eventflow.test` (password: `password`)

## Local CI Parity (`.github/workflows/ci.yml`)

Run these checks before pushing so all three CI jobs (`api`, `front`, `smoke`) pass:

1. **API checks**:
   ```bash
   docker compose exec api vendor/bin/php-cs-fixer check --diff
   docker compose exec api php bin/console lint:yaml config --parse-tags
   docker compose exec api php bin/console lint:container
   docker compose exec api php bin/console doctrine:schema:validate --skip-sync
   docker compose exec api php bin/phpunit
   ```
2. **Front checks**:
   ```bash
   docker compose exec front npm run lint
   docker compose exec front npm test -- --watch=false
   docker compose exec front npm run build
   ```
3. **Clean-clone guarantee**:
   - Never rely on manual DB edits; commit all Doctrine migrations in `api/migrations/`.
   - Never commit secrets (`api/.env.local` and root `.env` are gitignored).
   - Keep `api/.env` defaults valid for CI (`JWT_PASSPHRASE`, etc.).

## Important Gotchas

- **Worker code reload**: The `worker` container (`messenger:consume async`) does not reload PHP changes automatically. Always run `docker compose restart worker` after editing a Messenger message or handler.
- **Line endings on Windows**: Keep LF line endings (`api/docker-entrypoint.sh`, scripts). `.gitattributes` enforces LF.
- **Database branch choice**: `main`/`develop`/`ticket*` use PostgreSQL 16; `sqlite` branch uses SQLite. Doctrine migrations are not cross-compatible between them.
- **IDE autocompletion**: Run `docker compose cp api:/app/vendor ./api/` to copy `vendor/` locally after `composer require`.
