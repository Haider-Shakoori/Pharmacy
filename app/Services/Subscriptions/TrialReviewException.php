<?php

namespace App\Services\Subscriptions;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A projection of an independently verified, audited administrator decision.
 * Construct from durable central state only, never from request input.
 */
final readonly class TrialReviewException
{
    public function __construct(
        public string $pharmacyId,
        public string $attemptId,
        public string $auditReference,
        public DateTimeImmutable $approvedAt,
        public DateTimeImmutable $expiresAt,
    ) {
        foreach ([$pharmacyId, $attemptId, $auditReference] as $id) {
            if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $id) !== 1) {
                throw new InvalidArgumentException('Trial exception requires structured audit and scope identifiers.');
            }
        }

        $lifetime = $expiresAt->getTimestamp() - $approvedAt->getTimestamp();
        if ($approvedAt->getTimestamp() <= 0 || $lifetime < 1 || $lifetime > 24 * 60 * 60) {
            throw new InvalidArgumentException('Trial review exceptions can be valid for at most 24 hours.');
        }
    }

    public function appliesTo(string $pharmacyId, string $attemptId, DateTimeImmutable $serverNow): bool
    {
        return $pharmacyId === $this->pharmacyId && $attemptId === $this->attemptId
            && $this->approvedAt <= $serverNow && $serverNow < $this->expiresAt;
    }
}
