---
name: eventflow-front-feature
description: >-
  Build and test features in the EventFlow Angular 22 frontend (standalone
  components, signals, HttpClient services, JWT auth interceptor, Vitest tests,
  ESLint, Prettier). Use when modifying or adding Angular components, services,
  routes, or frontend unit tests in front/.
---

# EventFlow Frontend Feature Guide (Angular 22)

## Project Conventions (`front/src/app/`)

- **Standalone components & Signals**: Use standalone components (`imports: [...]`) and Angular `signal()` / `computed()` state rather than NgModules or complex RxJS subjects.
- **API calls & Proxy**: Always call relative `/api/...` paths in services (`front/src/app/*/*.service.ts`). In dev, `front/proxy.conf.js` forwards `/api/*` to the Symfony API and `authInterceptor` (`front/src/app/core/auth.interceptor.ts`) automatically attaches the JWT `Authorization: Bearer <token>` header and redirects to `/login` on `401`.
- **API Platform JSON-LD**: Collection endpoints return `{ member: T[], totalItems: number }`; unwrap `.member` in service methods (see `EventService.list()`).
- **Error isolation in UI**: Keep fatal load errors (which replace the list view) separate from inline action errors (registration/payment/download errors) so a failed action displays an alert without hiding the event list.

## Scaffolding & Dependencies

Run Angular CLI and npm inside the `front` container:
```bash
docker compose exec front npx ng generate component events/event-detail
docker compose exec front npx ng generate service registrations/registration
docker compose exec front npm install <package>
```

## Verification (Matches CI `front` Job)

Always run all three checks after frontend changes:
```bash
docker compose exec front npm run lint
docker compose exec front npm test -- --watch=false
docker compose exec front npm run build
```
To auto-format with Prettier:
```bash
docker compose exec front npx prettier --write src
```
