<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;

/**
 * Tests du ticket 4 (option A) : validation QR code atomique réservée à ROLE_SCANNER / ROLE_ADMIN.
 */
final class TicketScanTest extends ApiTestCase
{
    public function testSimpleUserCannotScanTickets(): void
    {
        $this->createUser('user@eventflow.test');

        static::createClient()->request('POST', '/api/tickets/scan', [
            'json' => ['ticketCode' => 'any-code'],
        ]);
        $this->assertResponseStatusCodeSame(401);

        $userClient = $this->createAuthenticatedClient('user@eventflow.test');
        $userClient->request('POST', '/api/tickets/scan', [
            'json' => ['ticketCode' => 'any-code'],
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testScannerValidatesTicketOnceAndRejectsDuplicateScan(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $this->createUser('scanner@eventflow.test', 'password', ['ROLE_SCANNER']);

        $event = (new Event())
            ->setTitle('Concert étudiant')
            ->setLocation('Amphi A')
            ->setCapacity(100)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);

        $registration = (new Registration())
            ->setUser($alice)
            ->setEvent($event)
            ->setRegisteredAt(new \DateTimeImmutable())
            ->setStatut(Registration::STATUT_CONFIRMED)
            ->setTicketCode('11111111-2222-4333-8444-555555555555');
        $this->em->persist($registration);
        $this->em->flush();

        $scannerClient = $this->createAuthenticatedClient('scanner@eventflow.test');

        // 1er scan -> 200 valid
        $scannerClient->request('POST', '/api/tickets/scan', [
            'json' => ['ticketCode' => '11111111-2222-4333-8444-555555555555'],
        ]);
        $this->assertResponseIsSuccessful();
        $first = $scannerClient->getResponse()->toArray();
        $this->assertSame('valid', $first['status']);
        $this->assertSame('alice@eventflow.test', $first['participant']);
        $this->assertNotEmpty($first['scannedAt']);

        // 2e scan du même billet -> 409 already_used avec l'heure du 1er scan
        $scannerClient->request('POST', '/api/tickets/scan', [
            'json' => ['ticketCode' => '11111111-2222-4333-8444-555555555555'],
        ]);
        $this->assertResponseStatusCodeSame(409);
        $second = $scannerClient->getResponse()->toArray(false);
        $this->assertSame('already_used', $second['status']);
        $this->assertSame($first['scannedAt'], $second['scannedAt']);
    }

    public function testAdminCanScanUnknownAndPendingTickets(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $this->createUser('admin@eventflow.test', 'password', ['ROLE_ADMIN']);

        $event = (new Event())
            ->setTitle('Soirée jeux')
            ->setLocation('Salle B')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);

        $pending = (new Registration())
            ->setUser($alice)
            ->setEvent($event)
            ->setRegisteredAt(new \DateTimeImmutable())
            ->setStatut(Registration::STATUT_PENDING)
            ->setTicketCode('pending-uuid-code');
        $this->em->persist($pending);
        $this->em->flush();

        $adminClient = $this->createAuthenticatedClient('admin@eventflow.test');

        $adminClient->request('POST', '/api/tickets/scan', [
            'json' => ['ticketCode' => 'unknown-code'],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertSame('unknown', $adminClient->getResponse()->toArray(false)['status']);

        $adminClient->request('POST', '/api/tickets/scan', [
            'json' => ['ticketCode' => 'pending-uuid-code'],
        ]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertSame('invalid', $adminClient->getResponse()->toArray(false)['status']);
    }

    public function testOfflineSyncTimestampIsPreserved(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $this->createUser('scanner@eventflow.test', 'password', ['ROLE_SCANNER']);

        $event = (new Event())
            ->setTitle('Atelier vélo')
            ->setLocation('Parking IUT')
            ->setCapacity(3)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);

        $registration = (new Registration())
            ->setUser($alice)
            ->setEvent($event)
            ->setRegisteredAt(new \DateTimeImmutable())
            ->setStatut(Registration::STATUT_CONFIRMED)
            ->setTicketCode('offline-uuid-code');
        $this->em->persist($registration);
        $this->em->flush();

        $offlineTimestamp = (new \DateTimeImmutable('-5 minutes'))->format(\DateTimeInterface::ATOM);
        $scannerClient = $this->createAuthenticatedClient('scanner@eventflow.test');
        $scannerClient->request('POST', '/api/tickets/scan', [
            'json' => [
                'ticketCode' => 'offline-uuid-code',
                'scannedAt' => $offlineTimestamp,
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $data = $scannerClient->getResponse()->toArray();
        $this->assertSame($offlineTimestamp, $data['scannedAt']);
    }
}
