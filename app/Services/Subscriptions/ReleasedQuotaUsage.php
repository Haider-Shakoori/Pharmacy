<?php

namespace App\Services\Subscriptions;

use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Licensing\StandaloneInstallationAllocation;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use LogicException;
use Stancl\Tenancy\Exceptions\TenantDatabaseDoesNotExistException;

/** Counts only records covered by one exact released subscription and tenant. */
final readonly class ReleasedQuotaUsage
{
    public function __construct(
        private DatabaseManager $database,
        private HostedReleasedPolicyAuthority $authority,
    ) {}

    public function read(Tenant $tenant, Subscription $subscription): ?array
    {
        // This reader is a central support observation, not a tenant runtime grant.
        if (tenancy()->initialized || (string) $subscription->business?->tenant_id !== (string) $tenant->getTenantKey()) {
            return null;
        }

        $subscriptionId = (string) $subscription->getKey();
        try {
            // Do not initialize a legacy or unprovisioned tenant simply to display
            // missing release evidence. The authority below revalidates under locks.
            $central = $this->database->connection('central');
            if (! $central->getSchemaBuilder()->hasTable('hosted_effective_publication_confirmations')
                || ! $central->table('hosted_effective_publication_confirmations')
                    ->where('subscription_id', $subscriptionId)->where('tenant_id', $tenant->getTenantKey())->exists()) {
                return null;
            }

            return $tenant->run(fn (): array => $this->authority->withReleased(
                (string) $tenant->id,
                $subscriptionId,
                function (EntitlementPolicy $policy, Connection $central) use ($subscriptionId): array {
                    $local = $this->database->connection(TenantQuotaGuard::CONNECTION);
                    $quota = $policy->toArray();
                    $devices = $central->table('licenses as l')->join('license_activations as a', 'a.license_id', '=', 'l.id')
                        ->where('l.subscription_id', $subscriptionId)->whereNull('a.revoked_at')
                        ->whereIn('a.platform', ['windows', 'android', 'ios'])
                        ->selectRaw('a.platform, count(*) as count')->groupBy('a.platform')->pluck('count', 'platform');
                    $standalone = $quota['edition'] === 'desktop_only';
                    $usage = [
                        'max_active_users' => $standalone ? null : $local->table('users')->where('is_active', true)->count(),
                        'max_branches' => $standalone ? null : $local->table('branches')->where('is_active', true)->count(),
                        'max_windows_devices' => (int) ($devices['windows'] ?? 0),
                        'max_android_devices' => (int) ($devices['android'] ?? 0),
                        'max_ios_devices' => (int) ($devices['ios'] ?? 0),
                        'max_lan_terminals' => null,
                    ];
                    $rows = [];
                    foreach ($usage as $resource => $count) {
                        $limit = $quota[$resource];
                        $rows[$resource] = [
                            'used' => $count,
                            'limit' => $limit,
                            'remaining' => $count === null ? null : max(0, $limit - $count),
                            'over_by' => $count === null ? null : max(0, $count - $limit),
                        ];
                    }

                    $reservedLan = $standalone && $central->getSchemaBuilder()->hasTable(StandaloneInstallationAllocation::TABLE)
                        ? (int) $central->table(StandaloneInstallationAllocation::TABLE)->where('subscription_id', $subscriptionId)->sum('max_lan_terminals')
                        : null;

                    return ['revision' => $quota['entitlement_version'], 'edition' => $quota['edition'], 'resources' => $rows, 'reserved_lan' => $reservedLan];
                },
            ));
        } catch (LogicException|QueryException|TenantDatabaseDoesNotExistException) {
            // Unavailable authority or observations are not 0 usage.
            return null;
        } finally {
            // Restore the platform context even if tenant initialization or the
            // authority callback fails before Tenant::run can restore it.
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }
}
