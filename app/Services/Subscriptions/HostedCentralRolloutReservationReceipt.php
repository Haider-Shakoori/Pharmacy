<?php

namespace App\Services\Subscriptions;

/** Durable coordination record only; this is not evidence of a runtime fence. */
final readonly class HostedCentralRolloutReservationReceipt
{
    public function __construct(
        public string $publicationId,
        public string $publicationDigest,
        public int $epoch,
    ) {}
}
