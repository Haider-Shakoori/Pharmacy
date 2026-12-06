<?php

namespace App\Services\Licensing;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionHealth;
use App\Enums\SubscriptionStatus;
use App\Models\License;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedReleasedPolicyAuthority;
use App\Services\Subscriptions\SubscriptionHealthService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;

/**
 * Supplies the same released policy to quotas and entitlement issuance.
 * This is a server-only boundary, not a substitute for credential validation
 * or device proof. The caller must authenticate both before issuing a token.
 */
final readonly class HostedReleasedLicenseAuthority
{
    public function __construct(
        private HostedReleasedPolicyAuthority $publications,
        private SubscriptionHealthService $health,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(PublishedLicenseEntitlement, CentralDeviceQuotaRuntime, CentralDeviceQuotaSubject, Connection): T  $operation
     * @return T
     */
    public function withCurrent(
        string $tenantId,
        string $subscriptionId,
        string $licenseId,
        int $expectedLicenseVersion,
        Closure $operation,
    ): mixed {
        return $this->publications->withReleased(
            $tenantId,
            $subscriptionId,
            function (EntitlementPolicy $policy, Connection $central, int $releasedAt) use ($tenantId, $subscriptionId, $licenseId, $expectedLicenseVersion, $operation): mixed {
                $license = License::query()->with(['subscription.business.tenant', 'subscription.license'])
                    ->where('subscription_id', $subscriptionId)->lockForUpdate()->find($licenseId);
                $subscription = $license?->subscription;
                if ($license === null || $license->getConnection() !== $central
                    || $license->version !== $expectedLicenseVersion || $license->status !== LicenseStatus::Active
                    || $license->revoked_at !== null || $subscription === null
                    || (string) $subscription->business?->tenant_id !== $tenantId
                    || ! in_array($subscription->status, [SubscriptionStatus::Trial, SubscriptionStatus::Active], true)
                    || ! in_array($this->health->forSubscription($subscription), [
                        SubscriptionHealth::Trial, SubscriptionHealth::Healthy, SubscriptionHealth::Expiring,
                    ], true)) {
                    throw $this->unavailable();
                }

                $expires = $subscription->status === SubscriptionStatus::Trial ? $subscription->trial_ends_at : $subscription->ends_at;
                $now = CarbonImmutable::now()->getTimestamp();
                if ($expires === null || $releasedAt > $now || $expires->getTimestamp() <= $now) {
                    throw $this->unavailable();
                }
                $revision = $policy->toArray()['entitlement_version'];
                $entitlement = new PublishedLicenseEntitlement(
                    $tenantId, $subscriptionId, $licenseId, $expectedLicenseVersion,
                    $revision, $releasedAt, $subscription->status, $expires->getTimestamp(), $policy,
                );
                $subject = new CentralDeviceQuotaSubject($tenantId, $subscriptionId, $licenseId, $expectedLicenseVersion, $revision);
                $quotas = new CentralDeviceQuotaRuntime(new ReleasedDeviceQuotaReader($central, $entitlement), true);

                return $operation($entitlement, $quotas, $subject, $central);
            },
        );
    }

    private function unavailable(): CentralDeviceQuotaUnavailable
    {
        return new CentralDeviceQuotaUnavailable('The released license is no longer current or usable.');
    }
}
