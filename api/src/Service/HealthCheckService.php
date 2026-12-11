<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Vérifie la disponibilité des dépendances critiques (base de données, RabbitMQ)
 * et l'état informatif des services tiers (SMTP, configuration Stripe).
 */
final class HealthCheckService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TcpProbeInterface $tcpProbe,
        #[Autowire('%env(MESSENGER_TRANSPORT_DSN)%')]
        private readonly string $messengerDsn,
        #[Autowire('%env(MAILER_DSN)%')]
        private readonly string $mailerDsn,
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private readonly string $stripeSecretKey,
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')]
        private readonly string $stripeWebhookSecret,
    ) {
    }

    /**
     * Exécute l'ensemble des sondes : database et rabbitmq conditionnent le code HTTP 200 vs 503 ;
     * mailer et stripe restent purement informatifs pour ne pas bloquer la stack ou la CI.
     *
     * @return array{healthy: bool, payload: array<string, mixed>}
     */
    public function check(): array
    {
        $healthy = true;

        $database = $this->checkDatabase();
        if ('ok' !== $database['status']) {
            $healthy = false;
        }

        $rabbitmq = $this->checkRabbitMq();
        if ('error' === $rabbitmq['status']) {
            $healthy = false;
        }

        $mailer = $this->checkMailer();
        $stripe = $this->checkStripe();

        return [
            'healthy' => $healthy,
            'payload' => [
                'status' => $healthy ? 'ok' : 'error',
                'checks' => [
                    'database' => $database,
                    'rabbitmq' => $rabbitmq,
                    'mailer' => $mailer,
                    'stripe' => $stripe,
                ],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function checkDatabase(): array
    {
        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();

            return ['status' => 'ok'];
        } catch (\Throwable $e) {
            return [
                'status' => 'error',
                'message' => 'Base de données inaccessible : '.$e->getMessage(),
            ];
        }
    }

    /**
     * @return array<string, string>
     */
    private function checkRabbitMq(): array
    {
        $parts = parse_url($this->messengerDsn);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (!\in_array($scheme, ['amqp', 'amqps'], true)) {
            return [
                'status' => 'skipped',
                'reason' => '' !== $scheme ? sprintf('Transport %s utilisé', $scheme) : 'Transport non AMQP',
            ];
        }

        $host = (string) ($parts['host'] ?? 'localhost');
        $port = (int) ($parts['port'] ?? ('amqps' === $scheme ? 5671 : 5672));

        if ($this->tcpProbe->isReachable($host, $port)) {
            return ['status' => 'ok'];
        }

        return [
            'status' => 'error',
            'message' => sprintf('Connexion TCP impossible vers RabbitMQ (%s:%d).', $host, $port),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function checkMailer(): array
    {
        $parts = parse_url($this->mailerDsn);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (!\in_array($scheme, ['smtp', 'smtps'], true)) {
            return [
                'status' => 'skipped',
                'reason' => '' !== $scheme ? sprintf('Transport %s utilisé', $scheme) : 'Transport non SMTP',
            ];
        }

        $host = (string) ($parts['host'] ?? 'localhost');
        $port = (int) ($parts['port'] ?? ('smtps' === $scheme ? 465 : 25));

        if ($this->tcpProbe->isReachable($host, $port)) {
            return ['status' => 'ok'];
        }

        return [
            'status' => 'degraded',
            'message' => sprintf('Serveur SMTP (%s:%d) temporairement injoignable.', $host, $port),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function checkStripe(): array
    {
        $configured = '' !== trim($this->stripeSecretKey) && '' !== trim($this->stripeWebhookSecret);

        return [
            'status' => $configured ? 'configured' : 'not_configured',
        ];
    }
}
