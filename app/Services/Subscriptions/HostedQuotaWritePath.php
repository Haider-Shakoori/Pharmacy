<?php

namespace App\Services\Subscriptions;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The compatibility flag alone cannot authorize an unguarded resource write.
 * Legacy NULL projections stay uncapped. Released or held tenants never fall
 * back to compatibility mode because a caller lacks middleware or migrations.
 */
final readonly class HostedQuotaWritePath
{
    public function __construct(
        private TenantContext $context,
        private ReleasedPolicyExecutionScope $scope,
        private HostedReleasedPolicyAuthority $authority,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $legacy
     * @param  Closure(Connection): T  $guarded
     * @param  (Closure(Closure(): T): T)|null  $legacyEnvelope
     * @return T
     */
    public function run(Closure $legacy, Closure $guarded, ?Closure $legacyEnvelope = null): mixed
    {
        if (! $this->context->has()) {
            throw new LogicException('Hosted quota changes require an active tenant context.');
        }

        $tenantId = $this->context->id();
        $tenant = DB::connection(TenantQuotaGuard::CONNECTION);
        $central = DB::connection('central');
        if ($tenant === $central || $tenant->getName() !== TenantQuotaGuard::CONNECTION || $central->getName() !== 'central') {
            throw new LogicException('Hosted quota changes require separate central and tenant connections.');
        }
        if (! $tenant->getSchemaBuilder()->hasTable(TenantQuotaGuard::TABLE)) {
            if (config('tenant_quotas.enabled', false)
                || $this->scope->hasTenant($tenant, $tenantId)
                || $this->hasLocalEvidence($tenant)
                || $this->hasCentralEvidence($central, $tenantId)) {
                throw new LogicException('Hosted quota state is unavailable for a protected tenant.');
            }

            return $legacyEnvelope === null ? $legacy() : $legacyEnvelope($legacy);
        }

        if ($this->scope->hasTenant($tenant, $tenantId) || $tenant->transactionLevel() !== 0) {
            return $guarded($tenant);
        }

        if ($central->transactionLevel() !== 0) {
            return $legacyEnvelope === null
                ? $guarded($tenant)
                : $legacyEnvelope(fn (): mixed => $guarded($tenant));
        }

        // Platform/background provisioners do not enter through web channel
        // middleware. For a successor contract acquire the same dual-store
        // execution scope as HTTP. Do not infer authority from this probe.
        if (($tenant->getSchemaBuilder()->hasTable(HostedEntitlementSuccessors::TENANT)
                && $tenant->table(HostedEntitlementSuccessors::TENANT)->useWritePdo()->exists())
            || ($central->getSchemaBuilder()->hasTable(HostedEntitlementSuccessors::CENTRAL)
                && $central->table(HostedEntitlementSuccessors::CENTRAL)->where('tenant_id', $tenantId)
                    ->whereNotNull('released_at_epoch')->useWritePdo()->exists())) {
            $subscriptionId = (string) $central->table('subscriptions')
                ->join('businesses', 'businesses.id', '=', 'subscriptions.business_id')
                ->where('businesses.tenant_id', $tenantId)->useWritePdo()->sole(['subscriptions.id'])->id;

            return $this->authority->withReleased($tenantId, $subscriptionId, fn (): mixed => $guarded($tenant));
        }

        // The actual mutation takes the tenant quota lock even for legacy
        // records. A rollout that starts after this probe is caught there.
        return $legacyEnvelope === null
            ? $guarded($tenant)
            : $legacyEnvelope(fn (): mixed => $guarded($tenant));
    }

    private function hasLocalEvidence(Connection $tenant): bool
    {
        foreach ([HostedTenantWriteHoldRehearsal::TABLE, HostedEntitlementSuccessors::TENANT] as $table) {
            if ($tenant->getSchemaBuilder()->hasTable($table) && $tenant->table($table)->useWritePdo()->exists()) {
                return true;
            }
        }
        $table = 'tenant_entitlement_publication_receipts';

        return $tenant->getSchemaBuilder()->hasTable($table)
            && $tenant->table($table)->where('observed_state', 'effective')->useWritePdo()->exists();
    }

    private function hasCentralEvidence(Connection $central, string $tenantId): bool
    {
        $tables = [
            'hosted_effective_publication_confirmations',
            'hosted_central_rollout_reservations',
            HostedCentralWriteHoldRehearsal::TABLE,
            HostedEntitlementSuccessors::CENTRAL,
        ];
        foreach ($tables as $table) {
            if ($central->getSchemaBuilder()->hasTable($table)
                && $central->table($table)->where('tenant_id', $tenantId)->useWritePdo()->exists()) {
                return true;
            }
        }

        return false;
    }
}
