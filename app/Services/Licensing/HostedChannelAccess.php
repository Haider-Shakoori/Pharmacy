<?php

namespace App\Services\Licensing;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedReleasedPolicyAuthority;
use App\Services\Subscriptions\HostedTenantWriteHoldRehearsal;
use App\Services\Subscriptions\SubscriptionHealthService;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Live admission and released web transaction boundary.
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

    /**
     * Released web mutations retain the business, subscription, publication,
     * tenant mutex and license locks until the tenant transaction commits.
     * Legacy requests also retain the initial-publication fence while writing.
     */
    public function mutateWeb(Closure $operation): Response
    {
        if (! $this->context->has()) {
            abort(403);
        }
        $tenantId = $this->context->id();
        $central = $this->database->connection('central');
        $id = (string) $central->table('subscriptions')
            ->join('businesses', 'businesses.id', '=', 'subscriptions.business_id')
            ->where('businesses.tenant_id', $tenantId)->useWritePdo()->sole(['subscriptions.id'])->id;
        try {
            $legacy = $this->isLegacy($id, $tenantId, $operation);
            if ($legacy instanceof Response) {
                return $legacy;
            }

            return $this->released->withReleased($tenantId, $id,
                function (EntitlementPolicy $policy, Connection $db, int $releasedAt) use ($id, $operation): Response {
                    $subscription = Subscription::query()->with('business.tenant')->lockForUpdate()->find($id);
                    $license = $subscription?->license()->lockForUpdate()->first();
                    if ($subscription === null || $license === null || ! $policy->toArray()['web']) {
                        abort(403, 'The current subscription does not authorize the web application.');
                    }
                    $subscription->setRelation('license', $license);
                    if (! $this->health->forSubscription($subscription)->isOperational() || $releasedAt > now()->getTimestamp()) {
                        abort(403, 'The subscription is not operational.');
                    }
                    $expiry = $subscription->status === SubscriptionStatus::Trial
                        ? $subscription->trial_ends_at : $subscription->ends_at;
                    if ($expiry === null || ! $expiry->isFuture()) {
                        abort(403, 'The subscription is not operational.');
                    }
                    $response = $operation();
                    // Laravel can render an exception as a redirect or error response
                    // inside its routing pipeline. Do not commit the failed operation.
                    if ($response->getStatusCode() >= 400 || isset($response->exception)) {
                        throw new RejectedWebMutation($response);
                    }
                    if (! $expiry->isFuture()) {
                        abort(403, 'The subscription expired before the operation completed.');
                    }

                    return $response;
                });
        } catch (RejectedWebMutation $rejected) {
            return $rejected->response;
        }
    }

    private function isLegacy(string $subscriptionId, string $tenantId, ?Closure $operation = null): bool|Response
    {
        if (! $this->context->has() || $this->context->id() !== $tenantId) {
            return false;
        }
        $central = $this->database->connection('central');
        $local = $this->database->connection('tenant');
        if ($central === $local || $local->getName() !== 'tenant') {
            return false;
        }

        return $central->transaction(function () use ($central, $local, $tenantId, $subscriptionId, $operation): bool|Response {
            if (! $this->legacy->allowsLocked($central, $subscriptionId)
                || ! $central->table('subscriptions')->join('businesses', 'businesses.id', '=', 'subscriptions.business_id')
                    ->where('subscriptions.id', $subscriptionId)->where('businesses.tenant_id', $tenantId)
                    ->useWritePdo()->exists()) {
                return false;
            }

            // A missing central marker must not turn an effective local
            // publication back into an unlicensed legacy session.
            return $local->transaction(function () use ($local, $operation, $subscriptionId): bool|Response {
                $mutex = $local->table(TenantQuotaGuard::TABLE)->where('id', 1);
                (clone $mutex)->update(['id' => 1]);
                $state = $mutex->lockForUpdate()->first();
                $legacy = $state !== null && $state->active_quota_policy === null
                    && ! $local->table(HostedTenantWriteHoldRehearsal::TABLE)->lockForUpdate()->first()
                    && ! $local->table('tenant_entitlement_publication_receipts')
                        ->where('observed_state', 'effective')->lockForUpdate()->first();
                if (! $legacy || $operation === null) {
                    return $legacy;
                }
                $subscription = Subscription::query()->with('business.tenant')->lockForUpdate()->find($subscriptionId);
                $license = $subscription?->license()->lockForUpdate()->first();
                if ($subscription === null || $license === null) {
                    abort(403);
                }
                $subscription->setRelation('license', $license);
                if (! $this->health->forSubscription($subscription)->isOperational()) {
                    abort(403);
                }
                $response = $operation();
                if ($response->getStatusCode() >= 400 || isset($response->exception)) {
                    throw new RejectedWebMutation($response);
                }

                return $response;
            });
        });
    }
}
