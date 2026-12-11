<?php

namespace App\Controller;

use App\Entity\Registration;
use App\Entity\User;
use App\Repository\RegistrationRepository;
use App\Service\TicketPdfGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Permet au participant connecté de télécharger son billet PDF depuis l'espace événements.
 */
final class TicketDownloadController
{
    public function __construct(
        private readonly RegistrationRepository $registrationRepository,
        private readonly TicketPdfGenerator $pdfGenerator,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/api/registrations/{id}/ticket', name: 'registration_ticket_download', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function __invoke(int $id, #[CurrentUser] ?User $user): Response
    {
        $registration = $this->registrationRepository->find($id);
        if (!$registration instanceof Registration) {
            throw new NotFoundHttpException('Inscription introuvable.');
        }

        // Vérifie que l'utilisateur connecté est bien le titulaire de l'inscription (403 sinon).
        if (!$user instanceof User || $registration->getUser()?->getId() !== $user->getId()) {
            throw new AccessDeniedHttpException('Vous ne pouvez pas télécharger le billet d\'un autre participant.');
        }

        if (Registration::STATUT_CONFIRMED !== $registration->getStatut()) {
            throw new BadRequestHttpException('Le billet n\'est disponible qu\'après confirmation du paiement.');
        }

        // Génère et persiste un ticketCode à la volée si le worker asynchrone ne l'a pas encore fait.
        $hadCode = null !== $registration->getTicketCode();
        $pdfContent = $this->pdfGenerator->generate($registration);
        if (!$hadCode) {
            $this->em->flush();
        }

        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            sprintf('billet-eventflow-%d.pdf', $registration->getId()),
        );

        return new Response($pdfContent, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition,
        ]);
    }
}
