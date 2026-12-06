<?php

namespace App\Services\Licensing;

use App\Models\Tenant;
use App\Models\Subscription;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedReleasedPolicyAuthority;
use App\Services\Subscriptions\HostedTenantWriteHoldRehearsal;
use App\Services\Subscriptions\SubscriptionHealthService;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Live admission boundary, not a transaction-level mutation fence.
 * No projected snapshot or client claim is sufficient for access.
 */
final readonly class HostedChannelAccess
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $context,
        private HostedLegacyActivationGuard $legacy,
        private HostedReleasedPolicyAuthority $released,
        private SubscriptionHealthService $health,
    ) {}

    public function webEvidence(): ChannelPolicyEvidence
    {
        if (! $this->context->has()) {
            return ChannelPolicyEvidence::projectedPolicyUnverified();
        }
        $tenantId = $this->context->id();
        $central = $this->database->connection('central');
        try {
            $subscription = $central->table('subscriptions')
                ->join('businesses', 'businesses.id', '=', 'subscriptions.business_id')
                ->where('businesses.tenant_id', $tenantId)->useWritePdo()
                ->sole(['subscriptions.id']);
            $id = (string) $subscription->id;

            if ($this->isLegacy($id, $tenantId)) {
                return ChannelPolicyEvidence::confirmedLegacy();
            }

            return $this->released->withReleased($tenantId, $id,
                function (EntitlementPolicy $policy, Connection $db, int $releasedAt) use ($id): ChannelPolicyEvidence {
                    $subscription = Subscription::query()->with(['business.tenant', 'license'])
                        ->lockForUpdate()->find($id);
                    if ($subscription === null || $subscription->getConnection() !== $db
                        || ! $this->health->forSubscription($subscription)->isOperational()
                        || $releasedAt > now()->getTimestamp()) {
                        return ChannelPolicyEvidence::projectedPolicyUnverified();
                    }

                    return ChannelPolicyEvidence::verifiedActive($policy);
                });
        } catch (\Exception) {
            // Do not expose database or publication details; unknown never
            // implies a legacy contract.
            return ChannelPolicyEvidence::projectedPolicyUnverified();
        }
    }

    /**
     * Existing v1 session and refresh contracts cannot carry the device-bound
     * released revision. They remain available only to genuine legacy tenants.
     */
    public function requireLegacyBearer(Tenant $tenant, string $subscriptionId): void
    {
        if (config('license_channel_access.enabled') !== true
            && config('license_standalone_activation.enabled') !== true
            && config('license_released_mobile.enabled') !== true) {
            return;
        }

        $previous = $this->context->has() ? $this->context->tenant() : null;
        try {
            $allowed = $previous?->id === $tenant->id
                ? $this->isLegacy($subscriptionId, (string) $tenant->id)
                : $this->context->run($tenant, fn (): bool => $this->isLegacy($subscriptionId, (string) $tenant->id));
        } catch (\Exception) {
            $allowed = false;
        } finally {
            // Tenant::run may alter context on an exception. Restore exactly.
            if ($this->context->has() && $this->context->id() !== $previous?->id) {
                $this->context->clear();
            }
            if ($previous !== null && ! $this->context->has()) {
                $this->context->set($previous);
            }
        }
        if (! $allowed) {
            throw new AuthenticationException('The application requires current released-policy authentication.');
        }
    }

    private function isLegacy(string $subscriptionId, string $tenantId): bool
    {
        if (! $this->context->has() || $this->context->id() !== $tenantId) {
            return false;
        }
        $central = $this->database->connection('central');
        $local = $this->database->connection('tenant');
        if ($central === $local || $local->getName() !== 'tenant') {
            return false;
        }
        return $central->transaction(function () use ($central, $local, $tenantId, $subscriptionId): bool {
            if (! $this->legacy->allowsLocked($central, $subscriptionId)
                || ! $central->table('subscriptions')->join('businesses', 'businesses.id', '=', 'subscriptions.business_id')
                    ->where('subscriptions.id', $subscriptionId)->where('businesses.tenant_id', $tenantId)
                    ->useWritePdo()->exists()) {
                return false;
            }
            // A missing central marker must not turn an effective local
            // publication back into an unlicensed legacy session.
            return $local->transaction(function () use ($local): bool {
                $state = $local->table(TenantQuotaGuard::TABLE)->where('id', 1)->lockForUpdate()->first();
                return $state !== null && $state->active_quota_policy === null
                    && ! $local->table(HostedTenantWriteHoldRehearsal::TABLE)->lockForUpdate()->first()
                    && ! $local->table('tenant_entitlement_publication_receipts')
                        ->where('observed_state', 'effective')->lockForUpdate()->first();
            });
        });
    }
}
