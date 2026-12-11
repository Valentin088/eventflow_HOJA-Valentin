<?php

namespace App\Controller;

use App\Entity\Event;
use App\Entity\ProcessedStripeEvent;
use App\Entity\Registration;
use App\Payment\InvalidWebhookSignatureException;
use App\Payment\PaymentGatewayInterface;
use App\Payment\WebhookEvent;
use App\Repository\RegistrationRepository;
use App\Service\TicketDispatcher;
use App\Service\TicketPdfGenerator;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reçoit les webhooks Stripe (sans JWT) pour confirmer ou libérer les inscriptions payantes.
 */
final class StripeWebhookController
{
    public function __construct(
        private readonly PaymentGatewayInterface $paymentGateway,
        private readonly EntityManagerInterface $em,
        private readonly RegistrationRepository $registrationRepository,
        private readonly TicketPdfGenerator $pdfGenerator,
        private readonly TicketDispatcher $ticketDispatcher,
    ) {
    }

    #[Route('/api/webhooks/stripe', name: 'stripe_webhook', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        $signature = (string) $request->headers->get('Stripe-Signature', '');

        // Vérification HMAC Stripe avant toute lecture ou écriture en base (400 si signature invalide).
        try {
            $event = $this->paymentGateway->constructWebhookEvent($payload, $signature);
        } catch (InvalidWebhookSignatureException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $confirmedRegistration = null;

        $this->em->getConnection()->beginTransaction();
        try {
            // Idempotence : ignore les événements déjà traités en cas de réessai Stripe.
            $alreadyProcessed = null !== $this->em->find(ProcessedStripeEvent::class, $event->id);
            if ($alreadyProcessed) {
                $this->em->getConnection()->commit();

                return new JsonResponse(['status' => 'already_processed']);
            }

            $this->em->persist(new ProcessedStripeEvent($event->id, $event->type));

            if ('checkout.session.completed' === $event->type) {
                $confirmedRegistration = $this->handleCheckoutCompleted($event);
            } elseif ('checkout.session.expired' === $event->type) {
                $this->handleCheckoutExpired($event);
            }

            $this->em->flush();
            $this->em->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->em->getConnection()->rollBack();
            throw $e;
        }

        // Dépose le message RabbitMQ après le commit pour que le worker voie le statut confirmed en base.
        if ($confirmedRegistration instanceof Registration) {
            $this->ticketDispatcher->dispatch($confirmedRegistration);
        }

        return new JsonResponse(['status' => 'ok']);
    }

    private function handleCheckoutCompleted(WebhookEvent $event): ?Registration
    {
        $registration = $this->findTargetRegistration($event);
        if (!$registration instanceof Registration) {
            return null;
        }

        if (Registration::STATUT_PENDING === $registration->getStatut()) {
            $registration->setStatut(Registration::STATUT_CONFIRMED);
            $this->pdfGenerator->ensureTicketCode($registration);

            return $registration;
        }

        return null;
    }

    private function handleCheckoutExpired(WebhookEvent $event): void
    {
        $registration = $this->findTargetRegistration($event);
        if (!$registration instanceof Registration || Registration::STATUT_PENDING !== $registration->getStatut()) {
            return;
        }

        $eventId = $registration->getEvent()?->getId();
        $lockedEvent = null !== $eventId
            ? $this->em->find(Event::class, $eventId, LockMode::PESSIMISTIC_WRITE)
            : null;

        $this->em->remove($registration);
        $this->em->flush();

        if ($lockedEvent instanceof Event) {
            $inscrits = $this->registrationRepository->countActiveForEvent($lockedEvent);
            $lockedEvent->setPlacesRestantes(max(0, $lockedEvent->getCapacity() - $inscrits));
        }
    }

    private function findTargetRegistration(WebhookEvent $event): ?Registration
    {
        if (null !== $event->registrationId) {
            $registration = $this->registrationRepository->find($event->registrationId);
            if ($registration instanceof Registration) {
                return $registration;
            }
        }

        if (null !== $event->sessionId) {
            return $this->registrationRepository->findOneBy(['stripeSessionId' => $event->sessionId]);
        }

        return null;
    }
}
