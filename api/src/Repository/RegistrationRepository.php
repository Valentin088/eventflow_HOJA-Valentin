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

    /** Compte les inscriptions occupant une place sur un événement. */
    public function countActiveForEvent(Event $event): int
    {
        return $this->count([
            'event' => $event,
            'statut' => Registration::STATUT_CONFIRMED,
        ]);
    }
}
