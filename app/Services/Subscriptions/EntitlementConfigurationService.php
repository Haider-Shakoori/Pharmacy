<?php

namespace App\Services\Subscriptions;

use App\Models\EntitlementConfigurationAudit;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

final readonly class EntitlementConfigurationService
{
    public const REASONS = ['initial_configuration', 'contract_change', 'correction'];

    public function __construct(private EntitlementResolver $resolver) {}

    /**
     * Preview a complete candidate without writing any state.
     * The revision shown here is a placeholder, not a persistence token.
     */
    public function preview(array $contract): EntitlementPolicy
    {
        return $this->withRevision($contract, 1);
    }

    /**
     * Copy plan values for a preview, not a persistent inheritance relationship.
     * The resulting preview can be edited before explicitly creating a snapshot.
     */
    public function previewFromPlan(Plan $plan, array $overrides = []): EntitlementPolicy
    {
        $id = $this->persistedId($plan);
        $persisted = Plan::query()->findOrFail($id);
        $policy = $this->resolver->resolveSubscription($persisted->getRawOriginal('entitlement_template'));

        if ($policy === null) {
            throw new InvalidArgumentException('This plan has no entitlement template.');
        }

        $contract = $this->resolver->provisionSnapshot($policy->toArray(), $overrides)->toArray();
        unset($contract['schema_version'], $contract['entitlement_version']);

        return $this->preview($contract);
    }

    public function savePlanTemplate(
        Plan $plan,
        PlatformAdmin $actor,
        array $contract,
        int $expectedRevision,
        string $reason,
    ): EntitlementPolicy {
        return $this->persist($plan, $actor, $contract, $expectedRevision, $reason, true);
    }

    public function saveSubscriptionSnapshot(
        Subscription $subscription,
        PlatformAdmin $actor,
        array $contract,
        int $expectedRevision,
        string $reason,
        bool $confirmLegacyOptIn = false,
    ): EntitlementPolicy {
        return $this->persist($subscription, $actor, $contract, $expectedRevision, $reason, $confirmLegacyOptIn);
    }

    private function persist(
        Plan|Subscription $input,
        PlatformAdmin $actor,
        array $contract,
        int $expectedRevision,
        string $reason,
        bool $allowInitialConfiguration,
    ): EntitlementPolicy {
        if ($expectedRevision < 0 || $expectedRevision > 2_147_483_647 || ! in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException('Invalid entitlement revision or audit reason.');
        }

        $this->preview($contract);
        $targetId = $this->persistedId($input);
        $actorId = $this->persistedId($actor);
        $isPlan = $input instanceof Plan;
        $target = $isPlan ? new Plan : new Subscription;
        $column = $isPlan ? 'entitlement_template' : 'entitlement_snapshot';
        $conn = $target->getConnection();

        if ((new PlatformAdmin)->getConnection() !== $conn || (new EntitlementConfigurationAudit)->getConnection() !== $conn) {
            throw new LogicException('Entitlement writes require a single central database connection.');
        }

        return $conn->transaction(function () use (
            $target, $targetId, $actorId, $contract, $expectedRevision, $reason, $allowInitialConfiguration, $isPlan, $column,
        ): EntitlementPolicy {
            $persistedActor = PlatformAdmin::query()->whereKey($actorId)->lockForUpdate()->first();
            if ($persistedActor === null || ! $persistedActor->is_active) {
                throw new AuthorizationException('An active platform administrator is required.');
            }

            $current = $target->newQuery()->whereKey($targetId)->lockForUpdate()->firstOrFail();
            $previous = $this->resolver->resolveSubscription($current->getRawOriginal($column));
            $old = $previous?->toArray();
            $revision = $old['entitlement_version'] ?? 0;

            if ($revision !== $expectedRevision) {
                throw new EntitlementRevisionConflict;
            }
            if ($revision === 0 && ! $allowInitialConfiguration) {
                throw new InvalidArgumentException('Explicit confirmation is required to configure a legacy subscription.');
            }
            if ($old !== null && $this->withRevision($contract, $revision)->toArray() === $old) {
                return $previous;
            }
            if ($revision >= 2_147_483_647) {
                throw new InvalidArgumentException('Entitlement revision range exhausted.');
            }

            $next = $this->withRevision($contract, $revision + 1);
            $new = $next->toArray();
            if (! $isPlan && $old !== null) {
                $this->preventSnapshotDowngrade($old, $new);
            }
            $fields = array_keys(array_filter(
                $new,
                static fn (mixed $value, string $key): bool => ! in_array($key, ['schema_version', 'entitlement_version'], true)
                    && ($old === null || ! array_key_exists($key, $old) || $old[$key] !== $value),
                ARRAY_FILTER_USE_BOTH,
            ));

            // Touch exactly one storage column. Do not fire billing model observers.
            $updated = $target->newQuery()->whereKey($targetId)->toBase()->update([
                $column => json_encode($new, JSON_THROW_ON_ERROR),
            ]);

            if ($updated !== 1) {
                throw new EntitlementRevisionConflict;
            }

            EntitlementConfigurationAudit::query()->create([
                'platform_admin_id' => $actorId,
                'target_type' => $isPlan ? 'plan' : 'subscription',
                'target_id' => $targetId,
                'previous_revision' => $revision,
                'new_revision' => $revision + 1,
                'previous_edition' => $previous?->edition->value,
                'new_edition' => $next->edition->value,
                'reason' => $reason,
                'changed_fields' => array_values($fields),
            ]);

            return $next;
        }, attempts: 3);
    }

    /**
     * Reductions require the later capacity and customer migration workflow.
     * This check does not activate, revoke, or validate an issued entitlement.
     */
    private function preventSnapshotDowngrade(array $old, array $new): void
    {
        if (isset($old['desktop_mode']) && (! isset($new['desktop_mode']) || $old['desktop_mode'] !== $new['desktop_mode'] || $old['mobile_mode'] !== $new['mobile_mode'])) {
            throw new InvalidArgumentException('Changing staged operating modes requires a separate transition review.');
        }

        $channels = ['web', 'desktop', 'mobile', 'desktop_cloud_sync'];
        $resources = [
            'max_active_users', 'max_branches', 'max_windows_devices', 'max_lan_terminals',
            'max_android_devices', 'max_ios_devices', 'offline_verification_seconds',
        ];

        foreach ($channels as $channel) {
            if ($old[$channel] && ! $new[$channel]) {
                throw new InvalidArgumentException('Removing access requires the subscription downgrade workflow.');
            }
        }
        foreach ($resources as $resource) {
            if ($old[$resource] > $new[$resource]) {
                throw new InvalidArgumentException('Reducing an allowance requires the subscription downgrade workflow.');
            }
        }
        if (array_diff($old['features'], $new['features']) !== []) {
            throw new InvalidArgumentException('Removing a feature requires the subscription downgrade workflow.');
        }
    }

    private function withRevision(array $contract, int $revision): EntitlementPolicy
    {
        if (array_key_exists('schema_version', $contract) || array_key_exists('entitlement_version', $contract)) {
            throw new InvalidArgumentException('Entitlement versions are assigned by the server.');
        }

        $explicit = array_key_exists('desktop_mode', $contract) || array_key_exists('mobile_mode', $contract);
        if ($explicit && config('entitlement_admin.mode_configuration_enabled') !== true) {
            throw new InvalidArgumentException('Operating mode configuration is disabled.');
        }

        return EntitlementPolicy::fromArray([
            'schema_version' => $explicit ? EntitlementPolicy::MODE_SCHEMA_VERSION : EntitlementPolicy::SCHEMA_VERSION,
            'entitlement_version' => $revision,
            ...$contract,
        ]);
    }

    private function persistedId(Model $record): string
    {
        $id = $record->getRawOriginal($record->getKeyName());
        if (! $record->exists || ! is_string($id) || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $id) !== 1) {
            throw new InvalidArgumentException('A persisted central record is required.');
        }

        return $id;
    }
}
