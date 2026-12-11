<?php

namespace App\Service;

/**
 * Sonde TCP légère sans dépendance réseau lourde, utilisée par HealthCheckService.
 */
final class StreamTcpProbe implements TcpProbeInterface
{
    public function isReachable(string $host, int $port, float $timeoutSeconds = 1.5): bool
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            sprintf('tcp://%s:%d', $host, $port),
            $errno,
            $errstr,
            $timeoutSeconds,
        );

        if (false === $socket) {
            return false;
        }

        fclose($socket);

        return true;
    }
}
