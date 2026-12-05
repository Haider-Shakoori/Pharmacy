<?php

namespace App\Services\Subscriptions;

use InvalidArgumentException;

/**
 * Fenced-store progress from the trusted server, never from a client request.
 * An epoch is monotonic within a store and must participate in later CAS.
 */
final readonly class HostedRolloutStoreObservation
{
    public function __construct(
        public HostedRolloutPhase $phase,
        public int $epoch,
        public int $activeRevision,
        public ?string $activeDigest,
        public ?string $boundPublicationDigest = null,
        public ?string $tenantQuotaDigest = null,
        public ?string $confirmationId = null,
    ) {
        if ($epoch < 0 || $activeRevision < 0
            || ($activeRevision === 0) !== ($activeDigest === null)
            || ($phase === HostedRolloutPhase::Ready) !== ($boundPublicationDigest === null)
            || ($phase === HostedRolloutPhase::Ready && $tenantQuotaDigest !== null)
            || $phase->isEffective() !== ($confirmationId !== null)) {
            throw new InvalidArgumentException('Hosted rollout evidence has an invalid state.');
        }

        foreach ([$activeDigest, $boundPublicationDigest, $tenantQuotaDigest] as $digest) {
            if ($digest !== null && preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
                throw new InvalidArgumentException('Hosted rollout evidence has an invalid digest.');
            }
        }
        if ($confirmationId !== null && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $confirmationId) !== 1) {
            throw new InvalidArgumentException('Effective evidence requires a valid confirmation identity.');
        }
    }
}
