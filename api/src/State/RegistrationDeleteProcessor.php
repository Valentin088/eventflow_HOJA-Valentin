<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\Registration;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Supprime une inscription et libère la place associée sous verrou pessimiste.
 */
final class RegistrationDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RegistrationRepository $registrationRepository,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        if (!$data instanceof Registration) {
            return null;
        }

        $eventId = $data->getEvent()?->getId();

        $this->em->getConnection()->beginTransaction();
        try {
            $lockedEvent = null !== $eventId
                ? $this->em->find(Event::class, $eventId, LockMode::PESSIMISTIC_WRITE)
                : null;

            $this->em->remove($data);
            $this->em->flush();

            if ($lockedEvent instanceof Event) {
                $inscrits = $this->registrationRepository->countActiveForEvent($lockedEvent);
                $lockedEvent->setPlacesRestantes(max(0, $lockedEvent->getCapacity() - $inscrits));
                $this->em->flush();
            }

            $this->em->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->em->getConnection()->rollBack();
            throw $e;
        }

        return null;
    }
}
