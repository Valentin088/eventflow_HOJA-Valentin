<?php

namespace App\Service;

/**
 * Teste la joignabilité TCP d'un service dépendant (ex. RabbitMQ, serveur SMTP).
 */
interface TcpProbeInterface
{
    public function isReachable(string $host, int $port, float $timeoutSeconds = 1.5): bool;
}
