<?php

namespace App\Controller;

use App\Entity\Registration;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Valide un billet à l'entrée par QR code (atomique sous verrou pessimiste).
 */
final class TicketScanController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RegistrationRepository $registrationRepository,
    ) {
    }

    #[Route('/api/tickets/scan', name: 'ticket_scan', methods: ['POST'])]
    #[IsGranted('ROLE_SCANNER')]
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $payload = $request->toArray();
        } catch (\Throwable) {
            return new JsonResponse([
                'status' => 'invalid',
                'message' => 'Corps JSON invalide.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $ticketCode = trim((string) ($payload['ticketCode'] ?? ''));
        if ('' === $ticketCode) {
            return new JsonResponse([
                'status' => 'invalid',
                'message' => 'Le code du billet (ticketCode) est requis.',
            ], Response::HTTP_BAD_REQUEST);
        }

        // Pré-recherche par UUID avant de poser un verrou pessimiste uniquement sur la ligne cible.
        $candidate = $this->registrationRepository->findOneBy(['ticketCode' => $ticketCode]);
        if (!$candidate instanceof Registration || null === $candidate->getId()) {
            return new JsonResponse([
                'status' => 'unknown',
                'message' => 'Billet inconnu.',
                'ticketCode' => $ticketCode,
            ], Response::HTTP_NOT_FOUND);
        }

        $registrationId = $candidate->getId();
        $requestedScannedAt = $this->parseOfflineTimestamp($payload['scannedAt'] ?? null);

        $this->em->getConnection()->beginTransaction();
        try {
            // Sérialise deux scanners simultanés : le second attend le COMMIT et reçoit alors 409 already_used.
            /** @var Registration|null $locked */
            $locked = $this->em->find(Registration::class, $registrationId, LockMode::PESSIMISTIC_WRITE);
            if (!$locked instanceof Registration) {
                $this->em->getConnection()->commit();

                return new JsonResponse([
                    'status' => 'unknown',
                    'message' => 'Billet inconnu.',
                    'ticketCode' => $ticketCode,
                ], Response::HTTP_NOT_FOUND);
            }

            $eventTitle = $locked->getEvent()?->getTitle();
            $participant = $locked->getUser()?->getEmail();

            if (Registration::STATUT_CONFIRMED !== $locked->getStatut()) {
                $this->em->getConnection()->commit();

                return new JsonResponse([
                    'status' => 'invalid',
                    'message' => 'Inscription non confirmée (paiement en attente).',
                    'ticketCode' => $ticketCode,
                    'eventTitle' => $eventTitle,
                    'participant' => $participant,
                ], Response::HTTP_BAD_REQUEST);
            }

            if (null !== $locked->getScannedAt()) {
                $firstScan = $locked->getScannedAt()->format(\DateTimeInterface::ATOM);
                $this->em->getConnection()->commit();

                return new JsonResponse([
                    'status' => 'already_used',
                    'message' => 'Billet déjà utilisé.',
                    'ticketCode' => $ticketCode,
                    'scannedAt' => $firstScan,
                    'eventTitle' => $eventTitle,
                    'participant' => $participant,
                ], Response::HTTP_CONFLICT);
            }

            $scanTime = $requestedScannedAt ?? new \DateTimeImmutable();
            $locked->setScannedAt($scanTime);
            $this->em->flush();
            $this->em->getConnection()->commit();

            return new JsonResponse([
                'status' => 'valid',
                'message' => 'Billet valide — accès autorisé.',
                'ticketCode' => $ticketCode,
                'scannedAt' => $scanTime->format(\DateTimeInterface::ATOM),
                'eventTitle' => $eventTitle,
                'participant' => $participant,
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            $this->em->getConnection()->rollBack();
            throw $e;
        }
    }

    /**
     * Valide un horodatage transmis après un scan hors-ligne en rejetant toute date future suspecte.
     */
    private function parseOfflineTimestamp(mixed $raw): ?\DateTimeImmutable
    {
        if (!\is_string($raw) || '' === trim($raw)) {
            return null;
        }

        try {
            $parsed = new \DateTimeImmutable($raw);
        } catch (\Throwable) {
            return null;
        }

        $now = new \DateTimeImmutable('+1 minute');
        if ($parsed > $now) {
            return null;
        }

        return $parsed;
    }
}
