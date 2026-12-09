<?php

namespace Tests\Unit\Licensing;

use App\Services\Licensing\NativeModeSessionClaims;
use App\Services\Subscriptions\EntitlementPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NativeOperatingModePolicyTest extends TestCase
{
    private function legacy(): array
    {
        return [
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'all_in_one',
            'web' => true, 'desktop' => true, 'mobile' => true, 'desktop_cloud_sync' => true,
            'max_active_users' => 5, 'max_branches' => 2, 'max_windows_devices' => 1,
            'max_lan_terminals' => 0, 'max_android_devices' => 1, 'max_ios_devices' => 1,
            'offline_verification_seconds' => 86400, 'features' => [],
        ];
    }

    private function policy(string $desktop, string $mobile): array
    {
        return array_replace($this->legacy(), [
            'schema_version' => 2,
            'desktop_cloud_sync' => $desktop === 'hybrid',
            'desktop_mode' => $desktop,
            'mobile_mode' => $mobile,
        ]);
    }

    public function test_all_nine_mode_combinations_are_independently_configurable_but_not_publishable(): void
    {
        foreach (['standalone_offline', 'online_only', 'hybrid'] as $desktop) {
            foreach (['standalone_offline', 'online_only', 'hybrid'] as $mobile) {
                $policy = EntitlementPolicy::fromArray($this->policy($desktop, $mobile));
                self::assertSame($desktop, $policy->toArray()['desktop_mode']);
                self::assertSame($mobile, $policy->toArray()['mobile_mode']);
                self::assertTrue($policy->usesExplicitModes());
                try {
                    $policy->assertPublishable();
                    self::fail('Unreleased native mode configuration was publishable.');
                } catch (InvalidArgumentException) {
                    self::assertTrue(true);
                }
            }
        }
    }

    public function test_legacy_contract_bytes_and_publication_remain_compatible(): void
    {
        $legacy = $this->legacy();
        $policy = EntitlementPolicy::fromArray($legacy);
        self::assertSame($legacy, $policy->toArray());
        self::assertFalse($policy->usesExplicitModes());
        $policy->assertPublishable();
    }

    public function test_session_claims_match_device_channel_revision_and_operation(): void
    {
        $policy = EntitlementPolicy::fromArray($this->policy('standalone_offline', 'online_only'));
        $desktop = NativeModeSessionClaims::forPolicy($policy, 'windows');
        $mobile = NativeModeSessionClaims::forPolicy($policy, 'ios');
        self::assertSame('standalone_offline', $desktop['native_mode']);
        self::assertSame('online_only', $mobile['native_mode']);
        NativeModeSessionClaims::requireOperation($policy, $desktop, 'windows', 'local_transaction');
        NativeModeSessionClaims::requireOperation($policy, $mobile, 'ios', 'cloud_operation');
        NativeModeSessionClaims::requireOperation($policy, $desktop, 'windows', 'license_verification');
        foreach ([
            [$desktop, 'windows', 'cloud_operation'],
            [$desktop, 'windows', 'synchronization'],
            [$mobile, 'ios', 'local_transaction'],
            [$mobile, 'ios', 'synchronization'],
            [$desktop, 'ios', 'local_transaction'],
            [array_replace($mobile, ['entitlement_version' => 2]), 'ios', 'cloud_operation'],
            [array_replace($mobile, ['native_mode' => 'hybrid']), 'ios', 'local_transaction'],
        ] as [$session, $platform, $operation]) {
            try {
                NativeModeSessionClaims::requireOperation($policy, $session, $platform, $operation);
                self::fail('Unauthorized native operation was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_invalid_mode_combinations_are_rejected(): void
    {
        $invalid = [
            array_replace($this->policy('online_only', 'hybrid'), ['desktop_cloud_sync' => true]),
            array_replace($this->policy('online_only', 'online_only'), ['max_lan_terminals' => 2]),
            array_replace($this->policy('standalone_offline', 'hybrid'), ['offline_verification_seconds' => 0]),
            $this->policy('disabled', 'hybrid'),
            $this->policy('online_only', 'unknown'),
            array_replace($this->policy('online_only', 'hybrid'), ['schema_version' => 1]),
            array_diff_key($this->policy('online_only', 'hybrid'), ['mobile_mode' => true]),
        ];
        foreach ($invalid as $candidate) {
            try {
                EntitlementPolicy::fromArray($candidate);
                self::fail('An invalid operating-mode combination was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
