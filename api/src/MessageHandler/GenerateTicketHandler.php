<?php

namespace App\MessageHandler;

use App\Entity\Registration;
use App\Message\GenerateTicket;
use App\Repository\RegistrationRepository;
use App\Service\TicketPdfGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;

/**
 * Traite de façon asynchrone les messages GenerateTicket (file RabbitMQ / worker).
 */
#[AsMessageHandler]
final class GenerateTicketHandler
{
    public function __construct(
        private readonly RegistrationRepository $registrationRepository,
        private readonly EntityManagerInterface $em,
        private readonly TicketPdfGenerator $pdfGenerator,
        private readonly MailerInterface $mailer,
    ) {
    }

    public function __invoke(GenerateTicket $message): void
    {
        $registration = $this->registrationRepository->find($message->registrationId);
        if (!$registration instanceof Registration) {
            return;
        }

        if (Registration::STATUT_CONFIRMED !== $registration->getStatut()) {
            return;
        }

        // Idempotence : si le billet a déjà été généré et envoyé, ne pas envoyer de doublon
        if (null !== $registration->getTicketSentAt()) {
            return;
        }

        $event = $registration->getEvent();
        $user = $registration->getUser();
        if (null === $event || null === $user) {
            return;
        }

        // Persiste le ticketCode avant l'envoi pour qu'il reste téléchargeable même si le SMTP échoue.
        $ticketCode = $this->pdfGenerator->ensureTicketCode($registration);
        $this->em->flush();

        $pdfContent = $this->pdfGenerator->generate($registration);

        $email = (new Email())
            ->from('noreply@eventflow.test')
            ->to($user->getEmail())
            ->subject(sprintf('Votre billet : %s', $event->getTitle()))
            ->text(sprintf(
                "Bonjour,\n\nVotre inscription à \"%s\" (%s, %s) est confirmée.\nVous trouverez votre billet avec QR code en pièce jointe (code : %s).\n\nÀ bientôt sur EventFlow !",
                $event->getTitle(),
                $event->getStartsAt()?->format('d/m/Y H:i') ?? '',
                $event->getLocation(),
                $ticketCode,
            ))
            ->attach(
                $pdfContent,
                sprintf('billet-eventflow-%d.pdf', $registration->getId()),
                'application/pdf',
            );

        $this->mailer->send($email);

        // Horodate l'envoi une fois le mailer accepté pour éviter tout doublon lors d'un retry.
        $registration->setTicketSentAt(new \DateTimeImmutable());
        $this->em->flush();
    }
}
