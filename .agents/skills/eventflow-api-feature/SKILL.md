---
name: eventflow-api-feature
description: >-
  Implement backend features in the EventFlow Symfony 7.4 and API Platform 5 API
  with Doctrine migrations, security expressions, pessimistic locking for concurrency,
  and ApiTestCase PHPUnit tests. Use when adding or modifying API entities, state
  processors, query extensions, controllers, or API tests in api/.
---

# EventFlow API Feature Guide

Follow these project conventions when extending `api/`.

## 1. Entities & API Platform 5 Operations

- Place entities in `api/src/Entity/` and repositories in `api/src/Repository/`.
- Declare explicit `security` expressions on every operation (`GetCollection`, `Get`, `Post`, `Patch`, `Delete`) in `#[ApiResource(operations: [...])]`. Never leave an `/api/*` operation unprotected by mistake.
- Use `#[Groups(['entity:read'])]` and `#[Groups(['entity:write'])]` strictly: never expose server-controlled fields (such as `user` owner or internal `statut`) in write groups if they are set server-side by a State Processor.
- Validate inputs with `Symfony\Component\Validator\Constraints as Assert`.

## 2. Ownership & State Extensions/Processors

- **Collection filtering by current user**: Implement `ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface` in `api/src/State/` (see [RegistrationOwnerExtension.php](../../../api/src/State/RegistrationOwnerExtension.php)) to restrict `GetCollection` queries to the authenticated user.
- **Custom write logic**: Implement `ApiPlatform\State\ProcessorInterface` (see [RegistrationProcessor.php](../../../api/src/State/RegistrationProcessor.php)) and bind it via `processor: MyProcessor::class` on the `Post` / `Patch` operation.
- Avoid calling `$em->flush()` inside Doctrine `postRemove` / `postPersist` lifecycle subscribers when updating related entities; prefer handling counter updates explicitly in a processor/service or via DQL/query count to avoid nested-flush side effects.

## 3. Concurrency & Database Integrity

For capacity-limited or single-use operations (registrations, ticket scanning):

1. Wrap the critical section in a database transaction (`$em->getConnection()->beginTransaction()` / `commit()` / `rollBack()`, or `$em->wrapInTransaction()`).
2. Acquire a pessimistic write lock on the parent aggregate:
   ```php
   $lockedEvent = $this->em->find(Event::class, $eventId, LockMode::PESSIMISTIC_WRITE);
   ```
3. Enforce uniqueness at the **database level** (`#[ORM\UniqueConstraint]`) as well as in application checks, and handle domain rejections cleanly (400/409/422) rather than 500 errors.

## 4. Migrations

1. Generate the migration inside the container:
   ```bash
   docker compose exec api php bin/console make:migration
   ```
2. Inspect the generated file in `api/migrations/` (verify PostgreSQL SQL, indexes, and `down()` method).
3. Apply and validate:
   ```bash
   docker compose exec api php bin/console doctrine:migrations:migrate --no-interaction
   docker compose exec api php bin/console doctrine:schema:validate --skip-sync
   ```

## 5. PHPUnit API Tests (`api/tests/Api/`)

- Extend `App\Tests\Api\ApiTestCase` (see [EventTest.php](../../../api/tests/Api/EventTest.php) and [RegistrationTest.php](../../../api/tests/Api/RegistrationTest.php)).
- Use `$this->createUser('email@eventflow.test')` and `$this->createAuthenticatedClient('email@eventflow.test')`.
- Test both the happy path and authorization/business-rule failures (401 unauthenticated, 403 forbidden, 400/422 rule violation).
- Run `docker compose exec api php bin/phpunit` and `docker compose exec api vendor/bin/php-cs-fixer check --diff` to verify.
