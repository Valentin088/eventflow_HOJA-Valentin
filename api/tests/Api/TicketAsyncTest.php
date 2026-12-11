<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Message\GenerateTicket;
use App\MessageHandler\GenerateTicketHandler;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;

/**
 * Tests du ticket 3 : message async GenerateTicket, PDF + QR code, mail, idempotence et téléchargement sécurisé.
 */
final class TicketAsyncTest extends ApiTestCase
{
    public function testConfirmingFreeRegistrationDispatchesGenerateTicketAsync(): void
    {
        $this->createUser('alice@eventflow.test');

        $event = (new Event())
            ->setTitle('Atelier vélo')
            ->setLocation('Parking IUT')
            ->setCapacity(5)
            ->setPrice(0)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $data = $client->getResponse()->toArray();
        $this->assertNotEmpty($data['ticketCode'] ?? null);

        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.async');
        $envelopes = $transport->getSent();
        $this->assertCount(1, $envelopes);
        $message = $envelopes[0]->getMessage();
        $this->assertInstanceOf(GenerateTicket::class, $message);
        $this->assertSame($data['id'], $message->registrationId);
    }

    public function testStripeWebhookDispatchesGenerateTicketAsync(): void
    {
        $alice = $this->createUser('alice@eventflow.test');

        $event = (new Event())
            ->setTitle('Concert étudiant')
            ->setLocation('Amphi A')
            ->setCapacity(10)
            ->setPlacesRestantes(9)
            ->setPrice(1500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);

        $registration = (new Registration())
            ->setUser($alice)
            ->setEvent($event)
            ->setRegisteredAt(new \DateTimeImmutable())
            ->setStatut(Registration::STATUT_PENDING)
            ->setStripeSessionId('cs_ticket_async');
        $this->em->persist($registration);
        $this->em->flush();

        $payload = json_encode([
            'id' => 'evt_ticket_async_1',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_ticket_async',
                    'object' => 'checkout.session',
                    'client_reference_id' => (string) $registration->getId(),
                    'metadata' => ['registration_id' => (string) $registration->getId()],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $timestamp = time();
        $secret = $_ENV['STRIPE_WEBHOOK_SECRET'] ?? 'whsec_test_secret';
        $sig = sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp.'.'.$payload, $secret));

        $client = static::createClient();
        $client->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => [
                'Content-Type' => 'application/json',
                'Stripe-Signature' => $sig,
            ],
        ]);

        $this->assertResponseIsSuccessful();

        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.async');
        $envelopes = $transport->getSent();
        $this->assertCount(1, $envelopes);
        $message = $envelopes[0]->getMessage();
        $this->assertInstanceOf(GenerateTicket::class, $message);
        $this->assertSame($registration->getId(), $message->registrationId);
    }

    public function testGenerateTicketHandlerSendsPdfAttachmentAndIsIdempotent(): void
    {
        $alice = $this->createUser('alice@eventflow.test');

        $event = (new Event())
            ->setTitle('Soirée jeux de société')
            ->setLocation('Salle polyvalente')
            ->setCapacity(30)
            ->setStartsAt(new \DateTimeImmutable('+7 days'));
        $this->em->persist($event);

        $registration = (new Registration())
            ->setUser($alice)
            ->setEvent($event)
            ->setRegisteredAt(new \DateTimeImmutable())
            ->setStatut(Registration::STATUT_CONFIRMED);
        $this->em->persist($registration);
        $this->em->flush();

        /** @var GenerateTicketHandler $handler */
        $handler = self::getContainer()->get(GenerateTicketHandler::class);
        $handler(new GenerateTicket($registration->getId()));

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertInstanceOf(Email::class, $email);
        if (!$email instanceof Email) {
            throw new \LogicException('Instance Email attendue.');
        }
        $this->assertEmailAddressContains($email, 'To', 'alice@eventflow.test');
        $this->assertEmailAttachmentCount($email, 1);

        $attachment = $email->getAttachments()[0];
        $this->assertStringStartsWith('%PDF-', $attachment->getBody());

        $this->em->clear();
        $updated = $this->em->find(Registration::class, $registration->getId());
        $this->assertNotNull($updated?->getTicketCode());
        $this->assertNotNull($updated?->getTicketSentAt());
        $firstCode = $updated->getTicketCode();

        // Idempotence : un second appel ne renvoie pas de nouveau mail et conserve le même ticketCode
        $handler(new GenerateTicket($registration->getId()));
        $this->assertEmailCount(1);

        $this->em->clear();
        $afterRetry = $this->em->find(Registration::class, $registration->getId());
        $this->assertSame($firstCode, $afterRetry?->getTicketCode());
    }

    public function testOwnerCanDownloadPdfAndOtherUserGets403(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');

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
            ->setStatut(Registration::STATUT_CONFIRMED);
        $this->em->persist($registration);
        $this->em->flush();

        $aliceClient = $this->createAuthenticatedClient('alice@eventflow.test');
        $aliceClient->request('GET', '/api/registrations/'.$registration->getId().'/ticket');

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $aliceClient->getResponse()->getContent());

        // Bob ne peut pas télécharger le billet d'Alice
        $bobClient = $this->createAuthenticatedClient('bob@eventflow.test');
        $bobClient->request('GET', '/api/registrations/'.$registration->getId().'/ticket');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDispatchPendingTicketsCommandEnqueuesMissingTickets(): void
    {
        $alice = $this->createUser('alice@eventflow.test');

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
            ->setStatut(Registration::STATUT_CONFIRMED);
        $this->em->persist($registration);
        $this->em->flush();

        $application = new Application(self::$kernel);
        $command = $application->find('app:tickets:dispatch-pending');
        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(0, $tester->getStatusCode());

        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.async');
        $this->assertCount(1, $transport->getSent());
    }
}
