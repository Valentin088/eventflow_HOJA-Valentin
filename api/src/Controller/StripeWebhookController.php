<?php

namespace App\Controller;

use App\Entity\Event;
use App\Entity\ProcessedStripeEvent;
use App\Entity\Registration;
use App\Payment\InvalidWebhookSignatureException;
use App\Payment\PaymentGatewayInterface;
use App\Payment\WebhookEvent;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class StripeWebhookController
{
    public function __construct(
        private readonly PaymentGatewayInterface $paymentGateway,
        private readonly EntityManagerInterface $em,
        private readonly RegistrationRepository $registrationRepository,
    ) {
    }

    #[Route('/api/webhooks/stripe', name: 'stripe_webhook', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        $signature = (string) $request->headers->get('Stripe-Signature', '');

        try {
            $event = $this->paymentGateway->constructWebhookEvent($payload, $signature);
        } catch (InvalidWebhookSignatureException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $this->em->getConnection()->beginTransaction();
        try {
            $alreadyProcessed = null !== $this->em->find(ProcessedStripeEvent::class, $event->id);
            if ($alreadyProcessed) {
                $this->em->getConnection()->commit();

                return new JsonResponse(['status' => 'already_processed']);
            }

            $this->em->persist(new ProcessedStripeEvent($event->id, $event->type));

            if ('checkout.session.completed' === $event->type) {
                $this->handleCheckoutCompleted($event);
            } elseif ('checkout.session.expired' === $event->type) {
                $this->handleCheckoutExpired($event);
            }

            $this->em->flush();
            $this->em->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->em->getConnection()->rollBack();
            throw $e;
        }

        return new JsonResponse(['status' => 'ok']);
    }

    private function handleCheckoutCompleted(WebhookEvent $event): void
    {
        $registration = $this->findTargetRegistration($event);
        if (!$registration instanceof Registration) {
            return;
        }

        if (Registration::STATUT_PENDING === $registration->getStatut()) {
            $registration->setStatut(Registration::STATUT_CONFIRMED);
        }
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
