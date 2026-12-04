<?php

namespace App\Payment;

final readonly class WebhookEvent
{
    public function __construct(
        public string $id,
        public string $type,
        public ?string $sessionId = null,
        public ?int $registrationId = null,
    ) {
    }
}
