<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\Registration;
use App\Payment\PaymentGatewayException;
use App\Payment\PaymentGatewayInterface;
use App\Repository\RegistrationRepository;
use App\Service\TicketDispatcher;
use App\Service\TicketPdfGenerator;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Gère la création d'une inscription : contrôle de jauge atomique, réservation payante Stripe
 * et déclenchement asynchrone du billet pour les événements gratuits.
 */
final class RegistrationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly RegistrationRepository $registrationRepository,
        private readonly PaymentGatewayInterface $paymentGateway,
        #[Autowire('%env(FRONT_URL)%')]
        private readonly string $frontUrl,
        private readonly LoggerInterface $logger,
        private readonly TicketPdfGenerator $pdfGenerator,
        private readonly TicketDispatcher $ticketDispatcher,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Registration
    {
        if (!$data instanceof Registration) {
            throw new BadRequestHttpException('Instance Registration attendue.');
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user) {
            throw new AccessDeniedException('Utilisateur non authentifié.');
        }

        $event = $data->getEvent();
        if (!$event) {
            throw new BadRequestHttpException('L\'événement est requis.');
        }

        if ($event->getStartsAt() < new \DateTimeImmutable()) {
            throw new BadRequestHttpException('Cet événement est déjà passé. Vous ne pouvez pas vous inscrire.');
        }

        $isPaid = false;

        $this->em->getConnection()->beginTransaction();
        try {
            // Verrou pessimiste sur l'événement pour sérialiser les inscriptions concurrentes
            $lockedEvent = $this->em->find(Event::class, $event->getId(), LockMode::PESSIMISTIC_WRITE);
            if (!$lockedEvent) {
                throw new BadRequestHttpException('Événement introuvable.');
            }

            // Vérification : pas déjà inscrit (doublon garanti aussi par la contrainte d'unicité en base)
            $alreadyRegistered = $this->registrationRepository
                ->count(['user' => $user, 'event' => $lockedEvent]) > 0;
            if ($alreadyRegistered) {
                throw new BadRequestHttpException('Vous êtes déjà inscrit à cet événement.');
            }

            // Vérification : jauge non atteinte (inscriptions confirmées + en attente de paiement)
            $inscrits = $this->registrationRepository->countActiveForEvent($lockedEvent);
            if ($inscrits >= $lockedEvent->getCapacity()) {
                throw new BadRequestHttpException('La jauge de cet événement est atteinte. Inscription refusée.');
            }

            $isPaid = $lockedEvent->getPrice() > 0;

            $lockedEvent->setPlacesRestantes($lockedEvent->getCapacity() - ($inscrits + 1));
            $this->em->persist($lockedEvent);

            $data->setUser($user);
            $data->setEvent($lockedEvent);
            $data->setRegisteredAt(new \DateTimeImmutable());
            $data->setStatut($isPaid ? Registration::STATUT_PENDING : Registration::STATUT_CONFIRMED);
            if (!$isPaid) {
                $this->pdfGenerator->ensureTicketCode($data);
            }
            $this->em->persist($data);

            $this->em->flush();
            $this->em->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->em->getConnection()->rollBack();
            throw $e;
        }

        // L'appel RabbitMQ ou Stripe s'effectue hors transaction DB pour éviter de bloquer le verrou SQL.
        if (!$isPaid) {
            $this->ticketDispatcher->dispatch($data);
        }

        if ($isPaid) {
            $baseFrontUrl = rtrim($this->frontUrl, '/');
            $successUrl = $baseFrontUrl.'/events?payment=success&session_id={CHECKOUT_SESSION_ID}';
            $cancelUrl = $baseFrontUrl.'/events?payment=cancelled&registration_id='.$data->getId();

            try {
                $session = $this->paymentGateway->createCheckoutSession($data, $successUrl, $cancelUrl);
                $data->setStripeSessionId($session->sessionId);
                $data->setCheckoutUrl($session->url);
                $this->em->flush();
            } catch (PaymentGatewayException $e) {
                $this->logger->warning('Création session Stripe Checkout impossible : '.$e->getMessage(), [
                    'registration_id' => $data->getId(),
                ]);
                // Restitue immédiatement la place réservée afin de ne pas bloquer la jauge en 503.
                $this->releaseFailedPendingRegistration($data);

                throw new ServiceUnavailableHttpException(null, 'Le service de paiement est momentanément indisponible. Veuillez réessayer plus tard.', $e);
            }
        }

        return $data;
    }

    /**
     * Libère la place réservée si la création de la session Stripe échoue.
     */
    private function releaseFailedPendingRegistration(Registration $registration): void
    {
        $eventId = $registration->getEvent()?->getId();
        $registrationId = $registration->getId();
        if (null === $registrationId) {
            return;
        }

        $this->em->getConnection()->beginTransaction();
        try {
            $lockedEvent = null !== $eventId
                ? $this->em->find(Event::class, $eventId, LockMode::PESSIMISTIC_WRITE)
                : null;
            $managedRegistration = $this->em->find(Registration::class, $registrationId);

            if ($managedRegistration instanceof Registration) {
                $this->em->remove($managedRegistration);
                $this->em->flush();
            }

            if ($lockedEvent instanceof Event) {
                $inscrits = $this->registrationRepository->countActiveForEvent($lockedEvent);
                $lockedEvent->setPlacesRestantes(max(0, $lockedEvent->getCapacity() - $inscrits));
                $this->em->flush();
            }

            $this->em->getConnection()->commit();
        } catch (\Throwable $rollbackError) {
            $this->em->getConnection()->rollBack();
            $this->logger->error('Échec du rollback de l\'inscription pending : '.$rollbackError->getMessage());
        }
    }
}
