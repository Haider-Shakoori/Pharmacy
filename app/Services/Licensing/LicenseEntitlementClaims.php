<?php

namespace App\Services\Licensing;

use App\Enums\EntitlementChannel;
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
        ?string $deviceKeyFingerprint = null,
        ?array $offlineAllocation = null,
    ): self {
        PublishedLicenseEntitlement::requireIdentity($activationId);
        PublishedLicenseEntitlement::requireIdentity($deviceId);
        if ($deviceKeyFingerprint !== null && preg_match('/\A[0-9a-f]{64}\z/', $deviceKeyFingerprint) !== 1) {
            throw new InvalidArgumentException('Invalid device key fingerprint.');
        }

        if ($issuedAt < $published->publishedAt || $issuedAt >= $published->subscriptionExpiresAt) {
            throw new InvalidArgumentException('No live publication exists at the requested issue time.');
        }

        $cap = match ($published->status) {
            SubscriptionStatus::Trial => self::TRIAL_CAP_SECONDS,
            SubscriptionStatus::Active => self::PAID_CAP_SECONDS,
            default => throw new InvalidArgumentException('The subscription cannot receive offline entitlements.'),
        };

        $policy = $published->policy->toArray();
        $modeClaims = $published->policy->usesExplicitModes()
            ? NativeModeSessionClaims::forPolicy($published->policy, $platform)
            : [];
        if ($modeClaims !== [] && in_array($platform, ['android', 'ios'], true)
            && $modeClaims['native_mode'] !== 'hybrid') {
            throw new InvalidArgumentException('Only hybrid mobile devices receive a hosted offline lease.');
        }
        if ($offlineAllocation !== null) {
            if ($platform !== 'windows' || $policy['edition'] !== 'desktop_only' || $deviceKeyFingerprint === null) {
                throw new InvalidArgumentException('Offline allocation requires a proof-bound standalone installation.');
            }
            $offlineAllocation = StandaloneInstallationAllocation::validate($policy, $offlineAllocation);
        }
        $channel = EntitlementChannel::tryFrom($platform);
        $platformAllowed = in_array($channel, [EntitlementChannel::Windows, EntitlementChannel::Android, EntitlementChannel::Ios], true)
            && $published->policy->allowsChannel($channel);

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
            ...($deviceKeyFingerprint === null ? [] : ['device_key_fingerprint' => $deviceKeyFingerprint]),
            'platform' => $platform,
            'subscription_status' => $published->status->value,
            'entitlement_version' => $published->publishedVersion,
            'published_at' => $published->publishedAt,
            'issued_at' => $issuedAt,
            'subscription_expires_at' => $published->subscriptionExpiresAt,
            'expires_at' => $issuedAt + $ttl,
            ...$modeClaims,
            'policy' => $policy,
            ...($offlineAllocation === null ? [] : ['offline_allocation' => $offlineAllocation]),
        ]);
    }

    public function toArray(): array
    {
        return $this->payload;
    }
}
