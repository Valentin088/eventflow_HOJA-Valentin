<?php

namespace App\EventSubscriber;

use App\Entity\Event;
use App\Entity\Registration;
use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\Persistence\Event\LifecycleEventArgs;

final class RegistrationSubscriber implements EventSubscriber
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function getSubscribedEvents(): array
    {
        return [Events::postRemove];
    }

    public function postRemove(LifecycleEventArgs $args): void
    {
        $entity = $args->getObject();
        if (!$entity instanceof Registration) {
            return;
        }

        $event = $entity->getEvent();
        if (!$event instanceof Event) {
            return;
        }

        // Recalcule les places restantes pour cet événement
        $inscrits = $this->em->getRepository(Registration::class)
            ->count(['event' => $event, 'statut' => Registration::STATUT_CONFIRMED]);
        $event->setPlacesRestantes($event->getCapacity() - $inscrits);
        $this->em->persist($event);
        $this->em->flush();
    }
}
