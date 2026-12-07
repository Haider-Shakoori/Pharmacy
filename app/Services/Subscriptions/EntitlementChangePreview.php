<?php

namespace App\Services\Subscriptions;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;

/**
 * Pure preflight preview. Callers must supply tenant-scoped observations and
 * consent/readiness evidence from authoritative, independently checked sources.
 * Never use this result as a publication or data transfer authorization.
 */
final class EntitlementChangePreview
{
    public const RESOURCES = [
        'max_active_users', 'max_branches', 'max_windows_devices',
        'max_lan_terminals', 'max_android_devices', 'max_ios_devices',
    ];

    public const MIGRATION_GATES = [
        'source_backup_verified', 'tenant_mapping_verified', 'dry_run_reconciled',
        'conflict_resolution_reviewed', 'rollback_verified',
    ];

    /**
     * @param  array<string, int|null>  $observedUsage  Omitted/null means unknown.
     * @param  array<string, bool|null>  $migrationReadiness  Omitted/null means unverified.
     */
    public function inspect(
        EntitlementPolicy $current,
        EntitlementPolicy $proposed,
        array $observedUsage = [],
        array $migrationReadiness = [],
        bool $dataMigrationConsented = false,
    ): EntitlementChangeImpact {
        $this->validateInputs($observedUsage, $migrationReadiness);
        $before = $current->toArray();
        $after = $proposed->toArray();
        $standalone = $before['desktop'] && ! $before['web'] && ! $before['mobile'] && ! $before['desktop_cloud_sync'];
        $migrationReview = ($standalone && ($after['web'] || $after['mobile'] || $after['desktop_cloud_sync']))
            || ($before['desktop'] && ! $before['desktop_cloud_sync'] && $after['desktop_cloud_sync']);

        $resources = $overLimit = $unknown = $reductions = $blockers = [];
        if ($after['entitlement_version'] <= $before['entitlement_version']) {
            $blockers[] = 'revision_not_advanced';
        }

        foreach (self::RESOURCES as $key) {
            $observed = $observedUsage[$key] ?? null;
            $resources[$key] = ['current' => $before[$key], 'proposed' => $after[$key], 'observed' => $observed];
            $reduced = $after[$key] < $before[$key];
            if ($reduced) {
                $reductions[] = $key;
            }
            if ($observed === null) {
                $unknown[] = $key;
                if ($reduced || $migrationReview) {
                    $blockers[] = 'unknown_usage:'.$key;
                }
            } elseif ($observed > $after[$key]) {
                $overLimit[] = $key;
                $blockers[] = 'over_limit:'.$key;
            }
        }

        if ($migrationReview) {
            if (! $dataMigrationConsented) {
                $blockers[] = 'data_migration_consent_required';
            }
            foreach (self::MIGRATION_GATES as $gate) {
                if (($migrationReadiness[$gate] ?? null) !== true) {
                    $blockers[] = match ($migrationReadiness[$gate] ?? null) {
                        false => 'migration_gate_failed:'.$gate,
                        default => 'migration_gate_unverified:'.$gate,
                    };
                }
            }
        }

        return new EntitlementChangeImpact(
            $before['entitlement_version'], $after['entitlement_version'], $resources, $overLimit, $unknown, $reductions,
            array_values(array_diff($this->enabledAccess($before), $this->enabledAccess($after))),
            array_values(array_diff($before['features'], $after['features'])),
            $before['offline_verification_seconds'] > $after['offline_verification_seconds'],
            $migrationReview, $blockers,
        );
    }

    /**
     * Collect authoritative usage inside the exact released transaction pair.
     * Offline usage is deliberately unknown; no browser input can supply it.
     */
    public function inspectLocked(
        HostedEntitlementPublication $prior,
        EntitlementPolicy $proposed,
        Connection $central,
        Connection $tenant,
        ReleasedPolicyExecutionScope $scope,
    ): EntitlementChangeImpact {
        if ($scope->currentPublication($central, $tenant, $prior->tenantId, $prior->subscriptionId) !== $prior) {
            throw new LogicException('Entitlement impact requires the exact released transaction scope.');
        }

        $current = $prior->reviewedPolicy();
        $policy = $current->toArray();
        $standalone = $policy['desktop'] && ! $policy['web'] && ! $policy['mobile'] && ! $policy['desktop_cloud_sync'];
        $devices = $central->table('licenses as l')->join('license_activations as a', 'a.license_id', '=', 'l.id')
            ->where('l.subscription_id', $prior->subscriptionId)->whereNull('a.revoked_at')
            ->whereIn('a.platform', ['windows', 'android', 'ios'])
            ->selectRaw('a.platform, count(*) as count')->groupBy('a.platform')->pluck('count', 'platform');

        return $this->inspect($current, $proposed, [
            'max_active_users' => $standalone ? null : $tenant->table('users')->where('is_active', true)->count(),
            'max_branches' => $standalone ? null : $tenant->table('branches')->where('is_active', true)->count(),
            'max_windows_devices' => (int) ($devices['windows'] ?? 0),
            'max_lan_terminals' => null,
            'max_android_devices' => (int) ($devices['android'] ?? 0),
            'max_ios_devices' => (int) ($devices['ios'] ?? 0),
        ]);
    }

    /** @return list<string> */
    private function enabledAccess(array $policy): array
    {
        return array_keys(array_filter([
            'web' => $policy['web'],
            'desktop' => $policy['desktop'],
            'mobile' => $policy['mobile'],
            'android' => $policy['mobile'] && $policy['max_android_devices'] > 0,
            'ios' => $policy['mobile'] && $policy['max_ios_devices'] > 0,
            'lan' => $policy['desktop'] && $policy['max_lan_terminals'] > 0,
            'desktop_cloud_sync' => $policy['desktop_cloud_sync'],
        ]));
    }

    private function validateInputs(array $usage, array $readiness): void
    {
        foreach ($usage as $key => $value) {
            if (! in_array($key, self::RESOURCES, true) || ($value !== null && (! is_int($value) || $value < 0))) {
                throw new InvalidArgumentException('Invalid entitlement usage observation.');
            }
        }
        foreach ($readiness as $key => $value) {
            if (! in_array($key, self::MIGRATION_GATES, true) || ($value !== null && ! is_bool($value))) {
                throw new InvalidArgumentException('Invalid data migration readiness evidence.');
            }
        }
    }
}
