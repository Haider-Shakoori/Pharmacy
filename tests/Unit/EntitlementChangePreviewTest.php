<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EntitlementChangePreview;
use App\Services\Subscriptions\EntitlementPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EntitlementChangePreviewTest extends TestCase
{
    public function test_reduction_reports_over_limit_and_unknown_without_treating_zero_as_unknown(): void
    {
        $result = (new EntitlementChangePreview)->inspect(
            $this->allInOne(1),
            $this->allInOne(2, ['max_active_users' => 2, 'max_branches' => 1, 'max_lan_terminals' => 0]),
            ['max_active_users' => 3, 'max_branches' => null, 'max_lan_terminals' => 0],
        );

        self::assertSame(['max_active_users'], $result->overLimitResources);
        self::assertContains('max_branches', $result->unknownUsage);
        self::assertNotContains('max_lan_terminals', $result->unknownUsage);
        self::assertSame(['max_active_users', 'max_branches', 'max_lan_terminals'], $result->reducedResourceLimits);
        self::assertSame(['current' => 1, 'proposed' => 0, 'observed' => 0], $result->resources['max_lan_terminals']);
        self::assertSame(['over_limit:max_active_users', 'unknown_usage:max_branches'], $result->blockers);
        self::assertFalse($result->readyForReview());
    }

    public function test_access_feature_and_offline_losses_are_reported_independently(): void
    {
        $result = (new EntitlementChangePreview)->inspect(
            $this->allInOne(1),
            $this->standalone(2, ['features' => ['inventory'], 'offline_verification_seconds' => 86_400]),
            $this->zeroUsage(),
        );

        self::assertSame(['web', 'mobile', 'android', 'ios', 'desktop_cloud_sync'], $result->accessLosses);
        self::assertSame(['reports'], $result->featureLosses);
        self::assertTrue($result->offlineVerificationReduced);
        self::assertFalse($result->requiresDataMigrationReview);
        self::assertTrue($result->readyForReview());
    }

    public function test_exact_capacity_is_allowed_but_kept_visible_as_a_reduction(): void
    {
        $result = (new EntitlementChangePreview)->inspect(
            $this->allInOne(1),
            $this->allInOne(2, ['max_active_users' => 2]),
            ['max_active_users' => 2],
        );

        self::assertSame(['max_active_users'], $result->reducedResourceLimits);
        self::assertSame([], $result->overLimitResources);
        self::assertTrue($result->readyForReview());
    }

    public function test_migration_flags_opt_in_and_each_missing_or_failed_readiness_gate(): void
    {
        $result = (new EntitlementChangePreview)->inspect(
            $this->standalone(4),
            $this->allInOne(5),
            ['max_active_users' => 2],
            ['source_backup_verified' => true, 'tenant_mapping_verified' => false],
        );

        self::assertTrue($result->requiresDataMigrationReview);
        self::assertContains('unknown_usage:max_branches', $result->blockers);
        self::assertContains('data_migration_consent_required', $result->blockers);
        self::assertContains('migration_gate_failed:tenant_mapping_verified', $result->blockers);
        self::assertContains('migration_gate_unverified:dry_run_reconciled', $result->blockers);
        self::assertNotContains('migration_gate_unverified:source_backup_verified', $result->blockers);
    }

    public function test_fully_evidenced_migration_preflight_still_recommends_separate_review(): void
    {
        $result = (new EntitlementChangePreview)->inspect(
            $this->standalone(4),
            $this->allInOne(5),
            $this->zeroUsage(),
            array_fill_keys(EntitlementChangePreview::MIGRATION_GATES, true),
            dataMigrationConsented: true,
        );

        self::assertTrue($result->requiresDataMigrationReview);
        self::assertTrue($result->readyForReview());
        self::assertSame([], $result->blockers);
    }

    public function test_same_or_older_revision_blocks_preflight_even_without_usage_conflicts(): void
    {
        foreach ([1, 2] as $proposed) {
            $result = (new EntitlementChangePreview)->inspect($this->allInOne(2), $this->allInOne($proposed));
            self::assertSame(['revision_not_advanced'], $result->blockers);
        }
    }

    public function test_existing_overage_is_reported_even_if_the_proposed_cap_is_unchanged(): void
    {
        $result = (new EntitlementChangePreview)->inspect(
            $this->allInOne(1),
            $this->allInOne(2),
            ['max_android_devices' => 2],
        );

        self::assertSame(['over_limit:max_android_devices'], $result->blockers);
        self::assertSame([], $result->reducedResourceLimits);
    }

    public function test_negative_resource_observation_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EntitlementChangePreview)->inspect($this->allInOne(1), $this->allInOne(2), ['max_branches' => -1]);
    }

    public function test_untyped_readiness_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EntitlementChangePreview)->inspect($this->standalone(1), $this->allInOne(2), [], ['rollback_verified' => 'yes']);
    }

    private function allInOne(int $revision, array $overrides = []): EntitlementPolicy
    {
        return EntitlementPolicy::fromArray(array_replace([
            'schema_version' => 1, 'entitlement_version' => $revision, 'edition' => 'all_in_one',
            'web' => true, 'desktop' => true, 'mobile' => true, 'desktop_cloud_sync' => true,
            'max_active_users' => 4, 'max_branches' => 2, 'max_windows_devices' => 1, 'max_lan_terminals' => 1,
            'max_android_devices' => 1, 'max_ios_devices' => 1, 'offline_verification_seconds' => 604_800,
            'features' => ['inventory', 'reports'],
        ], $overrides));
    }

    private function standalone(int $revision, array $overrides = []): EntitlementPolicy
    {
        $standalone = [
            'edition' => 'desktop_only', 'web' => false, 'mobile' => false, 'desktop_cloud_sync' => false,
            'max_android_devices' => 0, 'max_ios_devices' => 0,
        ];

        return $this->allInOne($revision, array_replace($standalone, $overrides));
    }

    private function zeroUsage(): array
    {
        return array_fill_keys(EntitlementChangePreview::RESOURCES, 0);
    }
}
