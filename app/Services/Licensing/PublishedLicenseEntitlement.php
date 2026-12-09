<?php

namespace App\Services\Licensing;

use App\Enums\SubscriptionStatus;
use App\Services\Subscriptions\EntitlementPolicy;
use InvalidArgumentException;

/**
 * The future publication repository must hydrate this from its active row only.
 * This object's validation is not a substitute for publication authorization.
 */
final readonly class PublishedLicenseEntitlement
{
    public function __construct(
        public string $tenantId,
        public string $subscriptionId,
        public string $licenseId,
        public int $licenseVersion,
        public int $publishedVersion,
        public int $publishedAt,
        public SubscriptionStatus $status,
        public int $subscriptionExpiresAt,
        public EntitlementPolicy $policy,
    ) {
        $policy->assertPublishable();
        foreach ([$tenantId, $subscriptionId, $licenseId] as $id) {
            self::requireIdentity($id);
        }

        if ($licenseVersion < 1 || $publishedVersion < 1 || $publishedAt < 1 || $subscriptionExpiresAt <= $publishedAt) {
            throw new InvalidArgumentException('The published license revision or timestamps are invalid.');
        }

        if ($policy->toArray()['entitlement_version'] !== $publishedVersion) {
            throw new InvalidArgumentException('The policy revision does not match the published revision.');
        }
    }

    public static function requireIdentity(string $identity): void
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $identity) !== 1) {
            throw new InvalidArgumentException('A valid license identity is required.');
        }
    }
}
