<?php

namespace App\Payment;

use App\Entity\Registration;

interface PaymentGatewayInterface
{
    /**
     * Crée une session de paiement hébergée et retourne son identifiant et son URL de redirection.
     *
     * @throws PaymentGatewayException si le prestataire est injoignable ou mal configuré
     */
    public function createCheckoutSession(Registration $registration, string $successUrl, string $cancelUrl): CheckoutSessionResult;

    /**
     * Vérifie la signature d'un webhook et extrait l'événement normalisé.
     *
     * @throws InvalidWebhookSignatureException si le contenu ou la signature sont invalides
     */
    public function constructWebhookEvent(string $payload, string $signatureHeader): WebhookEvent;
}
