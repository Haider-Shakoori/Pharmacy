<?php

namespace App\Services\Licensing;

use App\Enums\SubscriptionStatus;
use InvalidArgumentException;

final readonly class LicenseEntitlementClaims
{
    public const PURPOSE = 'license_entitlements';

    private const TRIAL_CAP_SECONDS = 86_400;

    private const PAID_CAP_SECONDS = 604_800;

    private function __construct(private array $payload) {}

    /**
     * Issue a device-bound offline entitlement; web access remains online only.
     * The caller must authorize the activation and load the active publication
     * and subscription state under the existing licensing transaction.
     */
    public static function forDevice(
        PublishedLicenseEntitlement $published,
        string $activationId,
        string $deviceId,
        string $platform,
        int $issuedAt,
    ): self {
        PublishedLicenseEntitlement::requireIdentity($activationId);
        PublishedLicenseEntitlement::requireIdentity($deviceId);

        if ($issuedAt < $published->publishedAt || $issuedAt >= $published->subscriptionExpiresAt) {
            throw new InvalidArgumentException('No live publication exists at the requested issue time.');
        }

        $cap = match ($published->status) {
            SubscriptionStatus::Trial => self::TRIAL_CAP_SECONDS,
            SubscriptionStatus::Active => self::PAID_CAP_SECONDS,
            default => throw new InvalidArgumentException('The subscription cannot receive offline entitlements.'),
        };

        $policy = $published->policy->toArray();
        $platformAllowed = match ($platform) {
            'windows' => $policy['desktop'] && $policy['max_windows_devices'] > 0,
            'android' => $policy['mobile'] && $policy['max_android_devices'] > 0,
            'ios' => $policy['mobile'] && $policy['max_ios_devices'] > 0,
            default => false,
        };

        if (! $platformAllowed || $policy['offline_verification_seconds'] === 0) {
            throw new InvalidArgumentException('Offline entitlements are not allowed for the selected device channel.');
        }

        $ttl = min(
            $policy['offline_verification_seconds'],
            $cap,
            $published->subscriptionExpiresAt - $issuedAt,
        );

        return new self([
            'v' => 1,
            'purpose' => self::PURPOSE,
            'license_id' => $published->licenseId,
            'license_version' => $published->licenseVersion,
            'subscription_id' => $published->subscriptionId,
            'tenant_id' => $published->tenantId,
            'activation_id' => $activationId,
            'device_id' => $deviceId,
            'platform' => $platform,
            'subscription_status' => $published->status->value,
            'entitlement_version' => $published->publishedVersion,
            'published_at' => $published->publishedAt,
            'issued_at' => $issuedAt,
            'subscription_expires_at' => $published->subscriptionExpiresAt,
            'expires_at' => $issuedAt + $ttl,
            'policy' => $policy,
        ]);
    }

    public function toArray(): array
    {
        return $this->payload;
    }
}
