<?php

namespace App\Command;

use App\Repository\RegistrationRepository;
use App\Service\TicketDispatcher;
use App\Service\TicketPdfGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rattrape les billets confirmés dont le mail n'a pas encore été envoyé (ex. après une panne RabbitMQ).
 */
#[AsCommand(
    name: 'app:tickets:dispatch-pending',
    description: 'Redépose dans la file async les billets confirmés non encore envoyés',
)]
final class DispatchPendingTicketsCommand
{
    public function __construct(
        private readonly RegistrationRepository $registrationRepository,
        private readonly TicketPdfGenerator $pdfGenerator,
        private readonly TicketDispatcher $ticketDispatcher,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        $registrations = $this->registrationRepository->findConfirmedWithoutSentTicket();
        if ([] === $registrations) {
            $output->writeln('Aucun billet confirmé en attente d\'envoi.');

            return Command::SUCCESS;
        }

        $dispatched = 0;
        foreach ($registrations as $registration) {
            $this->pdfGenerator->ensureTicketCode($registration);
        }
        $this->em->flush();

        foreach ($registrations as $registration) {
            if ($this->ticketDispatcher->dispatch($registration)) {
                ++$dispatched;
            }
        }

        $output->writeln(sprintf('%d billet(s) déposé(s) dans la file async.', $dispatched));

        return Command::SUCCESS;
    }
}
