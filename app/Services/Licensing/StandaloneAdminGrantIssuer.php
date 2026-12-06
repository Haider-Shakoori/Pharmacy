<?php

namespace App\Services\Licensing;

use App\Enums\EntitlementChannel;
use App\Enums\SubscriptionEdition;
use App\Enums\SubscriptionStatus;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Str;

/**
 * Unregistered issuance contract. The authority caller must lock the current
 * tenant, activation and approved publication and authorize initial setup.
 */
final readonly class StandaloneAdminGrantIssuer
{
    public const PURPOSE = 'standalone_admin_bootstrap';

    public function __construct(
        private SignedTokenVerifier $leases,
        private OfflineLeaseSigner $signer,
    ) {}

    public function issue(PublishedLicenseEntitlement $active, string $lease, string $activation, string $device, int $now): string
    {
        return $this->signer->sign($this->claimsFor($active, $lease, $activation, $device, $now));
    }

    /** @internal Shared with the non-routed enrollment ledger. */
    public function claimsFor(PublishedLicenseEntitlement $active, string $lease, string $activation, string $device, int $now): array
    {
        if (strlen($lease) > 8192 || $active->policy->edition !== SubscriptionEdition::DesktopOnly
            || ! $active->policy->allowsChannel(EntitlementChannel::Windows)
            || $active->policy->allowsChannel(EntitlementChannel::DesktopCloudSync)
            || ! in_array($active->status, [SubscriptionStatus::Active, SubscriptionStatus::Trial], true)
            || $now < $active->publishedAt || $now >= $active->subscriptionExpiresAt) {
            throw $this->reject();
        }
        PublishedLicenseEntitlement::requireIdentity($activation);
        PublishedLicenseEntitlement::requireIdentity($device);

        $claims = $this->leases->verify($lease, purpose: 'offline_lease', allowExpired: true);
        foreach ([
            'tenant_id' => $active->tenantId,
            'subscription_id' => $active->subscriptionId,
            'license_id' => $active->licenseId,
            'license_version' => $active->licenseVersion,
            'activation_id' => $activation,
            'device_id' => $device,
            'platform' => 'windows',
            'subscription_status' => $active->status->value,
        ] as $field => $expected) {
            if (($claims[$field] ?? null) !== $expected) {
                throw $this->reject();
            }
        }

        $issued = $claims['issued_at'] ?? null;
        $expires = $claims['expires_at'] ?? null;
        if (! is_int($issued) || ! is_int($expires) || $issued > $now || $expires <= $now) {
            throw $this->reject();
        }

        $until = min($now + 600, $expires, $active->subscriptionExpiresAt);
        foreach (['subscription_expires_at', 'trial_expires_at'] as $cutoff) {
            if ($cutoff === 'trial_expires_at' && $active->status !== SubscriptionStatus::Trial) {
                continue;
            }
            if (isset($claims[$cutoff])) {
                if (! is_int($claims[$cutoff]) || $claims[$cutoff] <= $now) {
                    throw $this->reject();
                }
                $until = min($until, $claims[$cutoff]);
            }
        }

        return [
            'v' => 1,
            'purpose' => self::PURPOSE,
            'edition' => SubscriptionEdition::DesktopOnly->value,
            'platform' => 'windows',
            'desktop_cloud_sync' => false,
            'grant_id' => (string) Str::ulid(),
            'tenant_id' => $active->tenantId,
            'subscription_id' => $active->subscriptionId,
            'license_id' => $active->licenseId,
            'license_version' => $active->licenseVersion,
            'activation_id' => $activation,
            'device_id' => $device,
            'lease_sha256' => hash('sha256', $lease),
            'issued_at' => $now,
            'expires_at' => $until,
        ];
    }

    private function reject(): AuthenticationException
    {
        return new AuthenticationException('Initial standalone administrator setup is not authorized.');
    }
}
