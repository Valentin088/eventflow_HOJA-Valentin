<?php

namespace App\Command;

use App\Entity\Event;
use App\Entity\Registration;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Libère les places des inscriptions restées en attente de paiement au-delà du TTL.
 */
#[AsCommand(
    name: 'app:registrations:expire-pending',
    description: 'Supprime les inscriptions pending expirées et libère les places',
)]
final class ExpirePendingRegistrationsCommand
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RegistrationRepository $registrationRepository,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option(description: 'Durée de validité en minutes avant expiration')]
        int $ttlMinutes = 30,
    ): int {
        $cutoff = new \DateTimeImmutable(sprintf('-%d minutes', max(1, $ttlMinutes)));
        $expired = $this->registrationRepository->findExpiredPending($cutoff);

        if ([] === $expired) {
            $output->writeln('Aucune inscription en attente expirée.');

            return Command::SUCCESS;
        }

        $removedCount = 0;
        $this->em->getConnection()->beginTransaction();
        try {
            /** @var array<int, Event> $affectedEvents */
            $affectedEvents = [];

            foreach ($expired as $registration) {
                $eventId = $registration->getEvent()?->getId();
                if (null !== $eventId && !isset($affectedEvents[$eventId])) {
                    $locked = $this->em->find(Event::class, $eventId, LockMode::PESSIMISTIC_WRITE);
                    if ($locked instanceof Event) {
                        $affectedEvents[$eventId] = $locked;
                    }
                }
                if (Registration::STATUT_PENDING === $registration->getStatut()) {
                    $this->em->remove($registration);
                    ++$removedCount;
                }
            }

            $this->em->flush();

            foreach ($affectedEvents as $event) {
                $inscrits = $this->registrationRepository->countActiveForEvent($event);
                $event->setPlacesRestantes(max(0, $event->getCapacity() - $inscrits));
            }

            $this->em->flush();
            $this->em->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->em->getConnection()->rollBack();
            throw $e;
        }

        $output->writeln(sprintf('%d inscription(s) expirée(s) supprimée(s).', $removedCount));

        return Command::SUCCESS;
    }
}
