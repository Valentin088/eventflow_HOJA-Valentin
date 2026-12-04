<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\ProcessedStripeEvent;
use App\Entity\Registration;
use App\Payment\CheckoutSessionResult;
use App\Payment\InvalidWebhookSignatureException;
use App\Payment\PaymentGatewayException;
use App\Payment\PaymentGatewayInterface;
use App\Payment\WebhookEvent;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests du ticket 2 : paiement Stripe Checkout, webhook signé, idempotence et expiration.
 */
final class StripePaymentTest extends ApiTestCase
{
    public function testPaidEventCreatesPendingRegistrationAndCountsInCapacity(): void
    {
        $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');

        $event = (new Event())
            ->setTitle('Concert étudiant')
            ->setLocation('Amphi A')
            ->setCapacity(1)
            ->setPrice(1500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->getKernelBrowser()->disableReboot();

        self::getContainer()->set(PaymentGatewayInterface::class, new class implements PaymentGatewayInterface {
            public function createCheckoutSession(Registration $registration, string $successUrl, string $cancelUrl): CheckoutSessionResult
            {
                return new CheckoutSessionResult('cs_test_123', 'https://checkout.stripe.test/pay/cs_test_123');
            }

            public function constructWebhookEvent(string $payload, string $signatureHeader): WebhookEvent
            {
                throw new InvalidWebhookSignatureException('Unused');
            }
        });

        $client->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->assertJsonContains([
            'statut' => Registration::STATUT_PENDING,
            'checkoutUrl' => 'https://checkout.stripe.test/pay/cs_test_123',
        ]);

        // La place pending compte dans la jauge : Bob ne peut pas s'inscrire
        $bobClient = $this->createAuthenticatedClient('bob@eventflow.test');
        $bobClient->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertJsonContains([
            'detail' => 'La jauge de cet événement est atteinte. Inscription refusée.',
        ]);
    }

    public function testStripeOutageReturns503AndReleasesReservedSeat(): void
    {
        $this->createUser('alice@eventflow.test');

        $event = (new Event())
            ->setTitle('Concert étudiant')
            ->setLocation('Amphi A')
            ->setCapacity(1)
            ->setPrice(1500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->getKernelBrowser()->disableReboot();

        self::getContainer()->set(PaymentGatewayInterface::class, new class implements PaymentGatewayInterface {
            public function createCheckoutSession(Registration $registration, string $successUrl, string $cancelUrl): CheckoutSessionResult
            {
                throw new PaymentGatewayException('Stripe injoignable');
            }

            public function constructWebhookEvent(string $payload, string $signatureHeader): WebhookEvent
            {
                throw new InvalidWebhookSignatureException('Unused');
            }
        });

        $client->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(503);
        $this->assertJsonContains([
            'detail' => 'Le service de paiement est momentanément indisponible. Veuillez réessayer plus tard.',
        ]);

        // Aucune inscription fantôme ni place bloquée
        $this->em->clear();
        $this->assertSame(0, $this->em->getRepository(Registration::class)->count(['event' => $event->getId()]));
        $refreshedEvent = $this->em->find(Event::class, $event->getId());
        $this->assertSame(1, $refreshedEvent?->getPlacesRestantes());
    }

    public function testWebhookRejectsInvalidSignatureWith400(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/webhooks/stripe', [
            'body' => '{"id":"evt_invalid","type":"checkout.session.completed"}',
            'headers' => [
                'Content-Type' => 'application/json',
                'Stripe-Signature' => 't=12345,v1=invalid_signature',
            ],
        ]);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testValidSignedWebhookConfirmsRegistrationAndIsIdempotent(): void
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
            ->setStripeSessionId('cs_test_valid');
        $this->em->persist($registration);
        $this->em->flush();

        $payload = json_encode([
            'id' => 'evt_test_completed_1',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_valid',
                    'object' => 'checkout.session',
                    'client_reference_id' => (string) $registration->getId(),
                    'metadata' => [
                        'registration_id' => (string) $registration->getId(),
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $signature = $this->signStripePayload($payload, $_ENV['STRIPE_WEBHOOK_SECRET'] ?? 'whsec_test_secret');

        $client = static::createClient();
        $client->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => [
                'Content-Type' => 'application/json',
                'Stripe-Signature' => $signature,
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['status' => 'ok']);

        $this->em->clear();
        $updated = $this->em->find(Registration::class, $registration->getId());
        $this->assertSame(Registration::STATUT_CONFIRMED, $updated?->getStatut());
        $this->assertNotNull($this->em->find(ProcessedStripeEvent::class, 'evt_test_completed_1'));

        // Rejeu du même événement Stripe : idempotent
        $client->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => [
                'Content-Type' => 'application/json',
                'Stripe-Signature' => $signature,
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['status' => 'already_processed']);
    }

    public function testExpirePendingCommandReleasesAbandonedSeats(): void
    {
        $alice = $this->createUser('alice@eventflow.test');

        $event = (new Event())
            ->setTitle('Concert étudiant')
            ->setLocation('Amphi A')
            ->setCapacity(3)
            ->setPlacesRestantes(2)
            ->setPrice(1500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);

        $expired = (new Registration())
            ->setUser($alice)
            ->setEvent($event)
            ->setRegisteredAt(new \DateTimeImmutable('-45 minutes'))
            ->setStatut(Registration::STATUT_PENDING);
        $this->em->persist($expired);
        $this->em->flush();
        $expiredId = $expired->getId();

        $application = new Application(self::$kernel);
        $command = $application->find('app:registrations:expire-pending');
        $tester = new CommandTester($command);
        $tester->execute(['--ttl-minutes' => 30]);

        $this->assertSame(0, $tester->getStatusCode());

        $this->em->clear();
        $this->assertNull($this->em->find(Registration::class, $expiredId));
        $this->assertSame(3, $this->em->find(Event::class, $event->getId())?->getPlacesRestantes());
    }

    private function signStripePayload(string $payload, string $secret): string
    {
        $timestamp = time();
        $signedPayload = $timestamp.'.'.$payload;
        $signature = hash_hmac('sha256', $signedPayload, $secret);

        return sprintf('t=%d,v1=%s', $timestamp, $signature);
    }
}
