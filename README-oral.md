# EventFlow — Explications techniques et oral (Ticket 1 : inscription et jauge)

Ce document répond aux questions d'architecture et d'oral posées dans [`docs/tickets/01-inscription-jauge.md`](docs/tickets/01-inscription-jauge.md).

---

## 1. Déroulement SQL par SQL quand deux personnes cliquent en même temps sur la dernière place

La logique critique se trouve dans [`api/src/State/RegistrationProcessor.php`](api/src/State/RegistrationProcessor.php) et sur la contrainte de table de [`api/src/Entity/Registration.php`](api/src/Entity/Registration.php).

Supposons un événement `#E` de `capacity = 3` avec déjà `2` inscrits confirmés (`places_restantes = 1`). Les requêtes **A** et **B** arrivent au même instant :

1. **Ouverture des transactions**
   - Requête A : `BEGIN;`
   - Requête B : `BEGIN;`

2. **Acquisition du verrou pessimiste (`LockMode::PESSIMISTIC_WRITE`)**
   - Requête A exécute `$em->find(Event::class, $eventId, LockMode::PESSIMISTIC_WRITE)`, ce qui génère :
     ```sql
     SELECT ... FROM event WHERE id = ? FOR UPDATE;
     ```
     PostgreSQL pose un **verrou exclusif d'écriture sur la ligne `#E`**.
   - Requête B exécute le même `SELECT ... FROM event WHERE id = ? FOR UPDATE`. Comme la ligne `#E` est verrouillée par A, **PostgreSQL bloque B en attente** jusqu'à la fin de la transaction de A.

3. **Vérifications et écriture de la requête A**
   - Vérification anti-doublon :
     ```sql
     SELECT COUNT(*) FROM registration WHERE user_id = ? AND event_id = ?;
     ```
   - Vérification de la jauge (`RegistrationRepository::countActiveForEvent`) :
     ```sql
     SELECT COUNT(*) FROM registration WHERE event_id = ? AND statut = 'confirmed';
     ```
     Résultat : `2 < 3` (1 place encore disponible).
   - Mise à jour et insertion :
     ```sql
     UPDATE event SET places_restantes = 0 WHERE id = ?;
     INSERT INTO registration (user_id, event_id, registered_at, statut) VALUES (?, ?, ?, 'confirmed');
     COMMIT;
     ```
   - Le `COMMIT` valide l'inscription de A et **libère le verrou `FOR UPDATE`**.

4. **Déblocage et rejet propre de la requête B**
   - Requête B sort de son attente et lit désormais l'état **validé après le `COMMIT` de A**.
   - Son `SELECT COUNT(*) FROM registration WHERE event_id = ? AND statut = 'confirmed'` renvoie maintenant `3`.
   - Comme `3 >= 3`, `RegistrationProcessor` lève `BadRequestHttpException('La jauge de cet événement est atteinte. Inscription refusée.')`.
   - Doctrine exécute `ROLLBACK;` et l'API renvoie **HTTP `400`** avec un message clair (sans jamais dépasser la jauge).

5. **Garantie anti-doublon en base**
   - Même si un utilisateur envoyait deux requêtes simultanées (avant le `COMMIT` du premier `INSERT`), la contrainte PostgreSQL `#[ORM\UniqueConstraint(name: 'unique_user_event', columns: ['user_id', 'event_id'])]` sur `registration` rend physiquement impossible toute ligne en double.

---

## 2. Places restantes : requête `COUNT` vs compteur stocké (`placesRestantes`)

| Approche | Avantages | Risques |
|---|---|---|
| **Calcul par `COUNT(*)`** | Toujours exact, impossible à désynchroniser | Coût d'agrégation à chaque lecture si fort volume |
| **Compteur stocké (`places_restantes`)** | Lecture `O(1)` directe dans `GET /api/events` | Risque de désynchronisation si un traitement oublie de le mettre à jour |

**Choix retenu dans ce projet (hybride)** :
- `Event::$placesRestantes` est stocké sur l'entité pour exposer instantanément les places restantes dans `GET /api/events` et `GET /api/events/{id}`.
- Lors de chaque écriture (`RegistrationProcessor` et `RegistrationDeleteProcessor`), la décision d'acceptation s'appuie sur `RegistrationRepository::countActiveForEvent()` exécuté **sous verrou pessimiste** (`LockMode::PESSIMISTIC_WRITE`), puis `placesRestantes` est recalculé (`capacity - inscrits`) dans la même transaction.

---

## 3. Cas de la branche `sqlite` et démonstration

- **SQLite** ne gère pas `SELECT ... FOR UPDATE`, mais sérialise les transactions d'écriture au niveau du fichier de base : une seule transaction écrivaine peut écrire à la fois. La démonstration reste donc valide, avec toutefois une contention globale sur le fichier (et non par ligne `event` comme PostgreSQL).
- **Commande de démonstration fournie** :
  ```bash
  docker compose exec api php bin/console app:demo:concurrency
  ```
  (`ConcurrencyDemoCommand` crée un événement de jauge `3`, lance `10` requêtes HTTP concurrentes et vérifie qu'exactement `3` inscriptions aboutissent.)
