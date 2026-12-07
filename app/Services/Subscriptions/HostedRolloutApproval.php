<?php

namespace App\Services\Subscriptions;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Projection of a verified rollout approval; it is never loaded from the UI.
 */
final readonly class HostedRolloutApproval
{
    public function __construct(
        public string $planDigest,
        public string $auditReference,
        public DateTimeImmutable $approvedAt,
        public DateTimeImmutable $expiresAt,
    ) {
        if (preg_match('/\A[0-9a-f]{64}\z/', $planDigest) !== 1
            || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $auditReference) !== 1
            || $approvedAt->getTimestamp() <= 0 || $expiresAt <= $approvedAt) {
            throw new InvalidArgumentException('Invalid rollout approval evidence.');
        }
    }

    public function appliesTo(string $planDigest, DateTimeImmutable $serverNow): bool
    {
        return hash_equals($this->planDigest, $planDigest)
            && $this->approvedAt <= $serverNow && $serverNow < $this->expiresAt;
    }
}
