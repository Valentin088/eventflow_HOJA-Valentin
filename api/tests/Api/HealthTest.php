<?php

namespace App\Tests\Api;

use App\Service\HealthCheckService;
use App\Service\TcpProbeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * Tests de la sonde /health (nominale 200 et dégradées 503).
 */
final class HealthTest extends ApiTestCase
{
    public function testHealthReturns200WhenDatabaseIsReachable(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health');

        $this->assertResponseIsSuccessful();
        $data = $client->getResponse()->toArray();
        $this->assertSame('ok', $data['status']);
        $this->assertSame('ok', $data['checks']['database']['status']);
        $this->assertContains($data['checks']['rabbitmq']['status'], ['ok', 'skipped']);
        $this->assertContains($data['checks']['mailer']['status'], ['ok', 'skipped']);
        $this->assertSame('configured', $data['checks']['stripe']['status']);
    }

    public function testHealthReturns200WhenAmqpAndSmtpProbesSucceed(): void
    {
        $client = static::createClient();
        $connection = self::getContainer()->get(Connection::class);

        $probe = new class implements TcpProbeInterface {
            public function isReachable(string $host, int $port, float $timeoutSeconds = 1.5): bool
            {
                return true;
            }
        };

        self::getContainer()->set(
            HealthCheckService::class,
            new HealthCheckService(
                $connection,
                $probe,
                'amqp://guest:guest@rabbitmq:5672/%2f/messages',
                'smtp://mailpit:1025',
                'sk_test_dummy',
                'whsec_dummy',
            ),
        );

        $client->request('GET', '/health');

        $this->assertResponseIsSuccessful();
        $data = $client->getResponse()->toArray();
        $this->assertSame('ok', $data['status']);
        $this->assertSame('ok', $data['checks']['database']['status']);
        $this->assertSame('ok', $data['checks']['rabbitmq']['status']);
        $this->assertSame('ok', $data['checks']['mailer']['status']);
        $this->assertSame('configured', $data['checks']['stripe']['status']);
    }

    public function testHealthReturns503WhenRabbitMqIsUnreachable(): void
    {
        $client = static::createClient();
        $connection = self::getContainer()->get(Connection::class);

        $probe = new class implements TcpProbeInterface {
            public function isReachable(string $host, int $port, float $timeoutSeconds = 1.5): bool
            {
                return false;
            }
        };

        self::getContainer()->set(
            HealthCheckService::class,
            new HealthCheckService(
                $connection,
                $probe,
                'amqp://guest:guest@rabbitmq:5672/%2f/messages',
                'smtp://mailpit:1025',
                '',
                '',
            ),
        );

        $client->request('GET', '/health');

        $this->assertResponseStatusCodeSame(503);
        $data = $client->getResponse()->toArray(false);
        $this->assertSame('error', $data['status']);
        $this->assertSame('ok', $data['checks']['database']['status']);
        $this->assertSame('error', $data['checks']['rabbitmq']['status']);
        $this->assertSame('degraded', $data['checks']['mailer']['status']);
        $this->assertSame('not_configured', $data['checks']['stripe']['status']);
    }

    public function testHealthStays200WhenOnlyMailerIsDegraded(): void
    {
        $client = static::createClient();
        $connection = self::getContainer()->get(Connection::class);

        $probe = new class implements TcpProbeInterface {
            public function isReachable(string $host, int $port, float $timeoutSeconds = 1.5): bool
            {
                return 'rabbitmq' === $host;
            }
        };

        self::getContainer()->set(
            HealthCheckService::class,
            new HealthCheckService(
                $connection,
                $probe,
                'amqp://guest:guest@rabbitmq:5672/%2f/messages',
                'smtp://mailpit:1025',
                'sk_test_dummy',
                'whsec_dummy',
            ),
        );

        $client->request('GET', '/health');

        $this->assertResponseIsSuccessful();
        $data = $client->getResponse()->toArray();
        $this->assertSame('ok', $data['status']);
        $this->assertSame('ok', $data['checks']['database']['status']);
        $this->assertSame('ok', $data['checks']['rabbitmq']['status']);
        $this->assertSame('degraded', $data['checks']['mailer']['status']);
        $this->assertSame('configured', $data['checks']['stripe']['status']);
    }

    public function testHealthReturns503WhenDatabaseFails(): void
    {
        $client = static::createClient();
        $brokenConnection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'path' => '/nonexistent_eventflow_dir/missing.db',
        ]);

        $probe = new class implements TcpProbeInterface {
            public function isReachable(string $host, int $port, float $timeoutSeconds = 1.5): bool
            {
                return true;
            }
        };

        self::getContainer()->set(
            HealthCheckService::class,
            new HealthCheckService(
                $brokenConnection,
                $probe,
                'doctrine://default',
                'null://null',
                '',
                '',
            ),
        );

        $client->request('GET', '/health');

        $this->assertResponseStatusCodeSame(503);
        $data = $client->getResponse()->toArray(false);
        $this->assertSame('error', $data['status']);
        $this->assertSame('error', $data['checks']['database']['status']);
    }
}
