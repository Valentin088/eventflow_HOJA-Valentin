<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;

/**
 * Tests du ticket 1 : inscription à un événement avec gestion de la jauge.
 */
final class RegistrationTest extends ApiTestCase
{
    public function testAuthenticatedUserCanRegisterToEvent(): void
    {
        $alice = $this->createUser('alice@eventflow.test');

        $event = (new Event())
            ->setTitle('Atelier vélo')
            ->setLocation('Salle 101')
            ->setCapacity(3)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->assertJsonContains([
            'event' => '/api/events/'.$event->getId(),
            'statut' => 'confirmed',
        ]);

        // Vérifie que placesRestantes a bien été décrémenté sur GET /api/events/{id}
        $client->request('GET', '/api/events/'.$event->getId());
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['placesRestantes' => 2]);

        // Vérifie en base que l'inscription existe
        $registration = $this->em->getRepository(Registration::class)->findOneBy([
            'user' => $alice,
            'event' => $event,
        ]);
        $this->assertNotNull($registration);
    }

    public function testRegistrationRefusedWhenCapacityFull(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $bob = $this->createUser('bob@eventflow.test');
        $carol = $this->createUser('carol@eventflow.test');

        $event = (new Event())
            ->setTitle('Atelier vélo')
            ->setLocation('Salle 101')
            ->setCapacity(2)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        // Deux inscrits remplissent la jauge
        $this->createRegistration($alice, $event);
        $this->createRegistration($bob, $event);

        // Carol tente de s'inscrire : doit être refusé
        $client = $this->createAuthenticatedClient('carol@eventflow.test');
        $client->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertJsonContains([
            'detail' => 'La jauge de cet événement est atteinte. Inscription refusée.',
        ]);
    }

    public function testUserCannotRegisterTwiceToSameEvent(): void
    {
        $alice = $this->createUser('alice@eventflow.test');

        $event = (new Event())
            ->setTitle('Atelier vélo')
            ->setLocation('Salle 101')
            ->setCapacity(5)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $this->createRegistration($alice, $event);

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertJsonContains([
            'detail' => 'Vous êtes déjà inscrit à cet événement.',
        ]);
    }

    public function testRegistrationRefusedForPastEvent(): void
    {
        $alice = $this->createUser('alice@eventflow.test');

        $event = (new Event())
            ->setTitle('Conférence passée')
            ->setLocation('Salle 1')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('-1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertJsonContains([
            'detail' => 'Cet événement est déjà passé. Vous ne pouvez pas vous inscrire.',
        ]);
    }

    public function testUserCannotSeeOtherUsersRegistrations(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $bob = $this->createUser('bob@eventflow.test');

        $event = (new Event())
            ->setTitle('Atelier vélo')
            ->setLocation('Salle 101')
            ->setCapacity(5)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        // Bob s'inscrit
        $this->createRegistration($bob, $event);

        // Alice liste ses propres inscriptions : elle ne doit pas voir celle de Bob
        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('GET', '/api/registrations');

        $this->assertResponseIsSuccessful();
        $content = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame(0, $content['totalItems'] ?? 0);
    }

    public function testAuthenticatedUserCanCancelRegistration(): void
    {
        $alice = $this->createUser('alice@eventflow.test');

        $event = (new Event())
            ->setTitle('Atelier vélo')
            ->setLocation('Salle 101')
            ->setCapacity(5)
            ->setPlacesRestantes(4)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $registration = $this->createRegistration($alice, $event);

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('DELETE', '/api/registrations/'.$registration->getId());

        $this->assertResponseStatusCodeSame(204);

        // L'inscription n'existe plus et la place est libérée
        $this->assertNull(
            $this->em->getRepository(Registration::class)->find($registration->getId())
        );
        $client->request('GET', '/api/events/'.$event->getId());
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['placesRestantes' => 5]);
    }

    public function testUserCannotCancelOtherUsersRegistration(): void
    {
        $this->createUser('alice@eventflow.test');
        $bob = $this->createUser('bob@eventflow.test');

        $event = (new Event())
            ->setTitle('Atelier vélo')
            ->setLocation('Salle 101')
            ->setCapacity(5)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $registration = $this->createRegistration($bob, $event);

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('DELETE', '/api/registrations/'.$registration->getId());

        $this->assertResponseStatusCodeSame(403);
    }

    /* ------------------------------------------------------------------ */
    /* Helpers */
    /* ------------------------------------------------------------------ */

    private function createRegistration(User $user, Event $event): Registration
    {
        $registration = new Registration();
        $registration->setUser($user);
        $registration->setEvent($event);
        $registration->setRegisteredAt(new \DateTimeImmutable());
        $registration->setStatut(Registration::STATUT_CONFIRMED);
        $this->em->persist($registration);
        $this->em->flush();

        return $registration;
    }
}
