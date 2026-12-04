<?php

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Registration;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Registration>
 */
class RegistrationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Registration::class);
    }

    /** Compte les inscriptions occupant une place sur un événement (confirmées et en attente de paiement). */
    public function countActiveForEvent(Event $event): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.event = :event')
            ->andWhere('r.statut IN (:statuts)')
            ->setParameter('event', $event)
            ->setParameter('statuts', [Registration::STATUT_CONFIRMED, Registration::STATUT_PENDING])
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return list<Registration> */
    public function findExpiredPending(\DateTimeImmutable $cutoff): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.statut = :statut')
            ->andWhere('r.registeredAt < :cutoff')
            ->setParameter('statut', Registration::STATUT_PENDING)
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->getResult();
    }

    /** @return list<Registration> */
    public function findConfirmedWithoutSentTicket(): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.statut = :statut')
            ->andWhere('r.ticketSentAt IS NULL')
            ->setParameter('statut', Registration::STATUT_CONFIRMED)
            ->getQuery()
            ->getResult();
    }
}
