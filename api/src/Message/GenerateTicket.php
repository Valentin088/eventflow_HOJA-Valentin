<?php

namespace App\Message;

/**
 * Demande de génération du billet PDF et d'envoi par mail en asynchrone.
 * Ne transporte que l'identifiant scalaire de l'inscription (pas d'entité Doctrine).
 */
final readonly class GenerateTicket
{
    public function __construct(public int $registrationId)
    {
    }
}
