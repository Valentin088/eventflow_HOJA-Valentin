<?php

namespace App\Payment;

use App\Entity\Registration;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Implémentation Stripe SDK de la passerelle de paiement et de validation des webhooks.
 */
final class StripePaymentGateway implements PaymentGatewayInterface
{
    public function __construct(
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private readonly string $secretKey,
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')]
        private readonly string $webhookSecret,
    ) {
    }

    public function createCheckoutSession(Registration $registration, string $successUrl, string $cancelUrl): CheckoutSessionResult
    {
        if ('' === trim($this->secretKey)) {
            throw new PaymentGatewayException('Clé API Stripe manquante (STRIPE_SECRET_KEY).');
        }

        $event = $registration->getEvent();
        $user = $registration->getUser();
        if (null === $event || null === $user || null === $registration->getId()) {
            throw new PaymentGatewayException('Inscription incomplète pour créer une session de paiement.');
        }

        try {
            $client = new StripeClient([
                'api_key' => $this->secretKey,
            ]);

            $session = $client->checkout->sessions->create([
                'mode' => 'payment',
                'customer_email' => $user->getEmail(),
                'client_reference_id' => (string) $registration->getId(),
                'metadata' => [
                    'registration_id' => (string) $registration->getId(),
                    'event_id' => (string) $event->getId(),
                ],
                'line_items' => [[
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => $event->getPrice(),
                        'product_data' => [
                            'name' => $event->getTitle(),
                        ],
                    ],
                    'quantity' => 1,
                ]],
                // Session Checkout valable 30 min (alignée sur app:registrations:expire-pending).
                'expires_at' => time() + 1800,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
            ]);

            if (empty($session->id) || empty($session->url)) {
                throw new PaymentGatewayException('Réponse Stripe Checkout incomplète.');
            }

            return new CheckoutSessionResult($session->id, $session->url);
        } catch (ApiErrorException|\Throwable $e) {
            if ($e instanceof PaymentGatewayException) {
                throw $e;
            }
            throw new PaymentGatewayException('Impossible de joindre Stripe : '.$e->getMessage(), 0, $e);
        }
    }

    public function constructWebhookEvent(string $payload, string $signatureHeader): WebhookEvent
    {
        if ('' === trim($this->webhookSecret) || '' === trim($signatureHeader)) {
            throw new InvalidWebhookSignatureException('Signature Stripe manquante ou secret non configuré.');
        }

        // Webhook::constructEvent exige le corps brut exact pour vérifier la signature HMAC.
        try {
            $event = Webhook::constructEvent($payload, $signatureHeader, $this->webhookSecret);
        } catch (\UnexpectedValueException|SignatureVerificationException $e) {
            throw new InvalidWebhookSignatureException('Signature Stripe invalide : '.$e->getMessage(), 0, $e);
        }

        $object = $event->data->object ?? null;
        $sessionId = \is_object($object) && isset($object->id) ? (string) $object->id : null;
        $rawRegistrationId = null;
        if (\is_object($object)) {
            $rawRegistrationId = $object->metadata->registration_id ?? $object->client_reference_id ?? null;
        }
        $registrationId = is_numeric($rawRegistrationId) ? (int) $rawRegistrationId : null;

        return new WebhookEvent(
            id: (string) $event->id,
            type: (string) $event->type,
            sessionId: $sessionId,
            registrationId: $registrationId,
        );
    }
}
