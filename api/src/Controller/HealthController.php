<?php

namespace App\Controller;

use App\Service\HealthCheckService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sonde de vie utilisée par Docker Compose, la CI et la démonstration de pannes.
 */
final class HealthController
{
    public function __construct(private readonly HealthCheckService $healthCheckService)
    {
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $result = $this->healthCheckService->check();

        return new JsonResponse(
            $result['payload'],
            $result['healthy'] ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
        );
    }
}
