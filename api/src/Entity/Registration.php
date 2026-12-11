<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Repository\RegistrationRepository;
use App\State\RegistrationDeleteProcessor;
use App\State\RegistrationProcessor;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Annotation\Groups;

#[ORM\Entity(repositoryClass: RegistrationRepository::class)]
#[ORM\Table(name: 'registration')]
#[ORM\UniqueConstraint(name: 'unique_user_event', columns: ['user_id', 'event_id'])]
#[ApiResource(
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            normalizationContext: ['groups' => ['registration:read']],
        ),
        new Post(
            security: "is_granted('ROLE_USER')",
            processor: RegistrationProcessor::class,
            denormalizationContext: ['groups' => ['registration:write']],
            normalizationContext: ['groups' => ['registration:read']],
        ),
        new Delete(
            security: "is_granted('ROLE_USER') and object.getUser() === user",
            processor: RegistrationDeleteProcessor::class,
        ),
    ],
)]
class Registration
{
    public const STATUT_CONFIRMED = 'confirmed';
    public const STATUT_PENDING = 'pending';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['registration:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'registrations')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['registration:read'])]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: Event::class, inversedBy: 'registrations')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['registration:read', 'registration:write'])]
    private ?Event $event = null;

    #[ORM\Column]
    #[Groups(['registration:read'])]
    private ?\DateTimeImmutable $registeredAt = null;

    #[ORM\Column(length: 20)]
    #[Groups(['registration:read'])]
    private string $statut = self::STATUT_CONFIRMED;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $stripeSessionId = null;

    #[ORM\Column(length: 36, unique: true, nullable: true)]
    #[Groups(['registration:read'])]
    private ?string $ticketCode = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['registration:read'])]
    private ?\DateTimeImmutable $ticketSentAt = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['registration:read'])]
    private ?\DateTimeImmutable $scannedAt = null;

    /** URL Stripe Checkout renvoyée à la création pour les événements payants (non persistée). */
    #[Groups(['registration:read'])]
    private ?string $checkoutUrl = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getEvent(): ?Event
    {
        return $this->event;
    }

    public function setEvent(?Event $event): static
    {
        $this->event = $event;

        return $this;
    }

    public function getRegisteredAt(): ?\DateTimeImmutable
    {
        return $this->registeredAt;
    }

    public function setRegisteredAt(\DateTimeImmutable $registeredAt): static
    {
        $this->registeredAt = $registeredAt;

        return $this;
    }

    public function getStatut(): string
    {
        return $this->statut;
    }

    public function setStatut(string $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function getStripeSessionId(): ?string
    {
        return $this->stripeSessionId;
    }

    public function setStripeSessionId(?string $stripeSessionId): static
    {
        $this->stripeSessionId = $stripeSessionId;

        return $this;
    }

    public function getCheckoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    public function setCheckoutUrl(?string $checkoutUrl): static
    {
        $this->checkoutUrl = $checkoutUrl;

        return $this;
    }

    public function getTicketCode(): ?string
    {
        return $this->ticketCode;
    }

    public function setTicketCode(?string $ticketCode): static
    {
        $this->ticketCode = $ticketCode;

        return $this;
    }

    public function getTicketSentAt(): ?\DateTimeImmutable
    {
        return $this->ticketSentAt;
    }

    public function setTicketSentAt(?\DateTimeImmutable $ticketSentAt): static
    {
        $this->ticketSentAt = $ticketSentAt;

        return $this;
    }

    public function getScannedAt(): ?\DateTimeImmutable
    {
        return $this->scannedAt;
    }

    public function setScannedAt(?\DateTimeImmutable $scannedAt): static
    {
        $this->scannedAt = $scannedAt;

        return $this;
    }
}
