<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Mémorise les événements Stripe déjà traités pour garantir l'idempotence des webhooks.
 */
#[ORM\Entity]
#[ORM\Table(name: 'processed_stripe_event')]
class ProcessedStripeEvent
{
    #[ORM\Id]
    #[ORM\Column(length: 255)]
    private string $eventId;

    #[ORM\Column(length: 100)]
    private string $type;

    #[ORM\Column]
    private \DateTimeImmutable $processedAt;

    public function __construct(string $eventId, string $type)
    {
        $this->eventId = $eventId;
        $this->type = $type;
        $this->processedAt = new \DateTimeImmutable();
    }

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getProcessedAt(): \DateTimeImmutable
    {
        return $this->processedAt;
    }
}
