<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\Registration;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class RegistrationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Registration
    {
        if (!$data instanceof Registration) {
            throw new \InvalidArgumentException('Expected a Registration instance.');
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user) {
            throw new AccessDeniedException('Utilisateur non authentifié.');
        }

        $event = $data->getEvent();
        if (!$event) {
            throw new \InvalidArgumentException('L\'événement est requis.');
        }

        // Vérification : l'événement ne doit pas être passé
        if ($event->getStartsAt() < new \DateTimeImmutable()) {
            throw new \DomainException('Cet événement est déjà passé. Vous ne pouvez pas vous inscrire.');
        }

        $this->em->getConnection()->beginTransaction();
        try {
            // Verrou pessimiste sur l'événement pour sérialiser les inscriptions concurrentes
            $lockedEvent = $this->em->find(Event::class, $event->getId(), LockMode::PESSIMISTIC_WRITE);
            if (!$lockedEvent) {
                throw new \DomainException('Événement introuvable.');
            }

            // Vérification : pas déjà inscrit (doublon garanti aussi par la contrainte d'unicité en base)
            $alreadyRegistered = $this->em->getRepository(Registration::class)
                ->count(['user' => $user, 'event' => $lockedEvent]) > 0;
            if ($alreadyRegistered) {
                throw new \DomainException('Vous êtes déjà inscrit à cet événement.');
            }

            // Vérification : jauge non atteinte (inscriptions confirmées seulement)
            $inscrits = $this->em->getRepository(Registration::class)
                ->count(['event' => $lockedEvent, 'statut' => Registration::STATUT_CONFIRMED]);
            if ($inscrits >= $lockedEvent->getCapacity()) {
                throw new \DomainException('La jauge de cet événement est atteinte. Inscription refusée.');
            }

            // Mise à jour des places restantes sur l'événement
            $lockedEvent->setPlacesRestantes($lockedEvent->getCapacity() - ($inscrits + 1));
            $this->em->persist($lockedEvent);

            // Création de l'inscription
            $data->setUser($user);
            $data->setRegisteredAt(new \DateTimeImmutable());
            $data->setStatut(Registration::STATUT_CONFIRMED);
            $this->em->persist($data);

            $this->em->flush();
            $this->em->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->em->getConnection()->rollBack();
            throw $e;
        }

        return $data;
    }
}
