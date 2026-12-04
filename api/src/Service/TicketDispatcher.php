<?php

namespace App\Service;

use App\Entity\Registration;
use App\Message\GenerateTicket;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Déclenche la génération asynchrone du billet sans bloquer l'inscription si RabbitMQ est injoignable.
 */
final class TicketDispatcher
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function dispatch(Registration $registration): bool
    {
        $registrationId = $registration->getId();
        if (null === $registrationId || Registration::STATUT_CONFIRMED !== $registration->getStatut()) {
            return false;
        }

        try {
            $this->messageBus->dispatch(new GenerateTicket($registrationId));

            return true;
        } catch (ExceptionInterface $e) {
            $this->logger->error('RabbitMQ indisponible lors du dépôt de GenerateTicket : '.$e->getMessage(), [
                'registration_id' => $registrationId,
            ]);

            return false;
        }
    }
}
