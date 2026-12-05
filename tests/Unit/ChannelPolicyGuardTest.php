<?php

namespace Tests\Unit;

use App\Enums\SubscriptionEdition;
use App\Services\Licensing\ChannelOperation;
use App\Services\Licensing\ChannelPolicyDecision;
use App\Services\Licensing\ChannelPolicyEvidence;
use App\Services\Licensing\ChannelPolicyGuard;
use App\Services\Subscriptions\EntitlementPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ChannelPolicyGuardTest extends TestCase
{
    #[DataProvider('editionCases')]
    public function test_all_channel_operations_for_verified_active_profiles(EntitlementPolicy $policy, array $expectedAllowed): void
    {
        $guard = new ChannelPolicyGuard;
        $evidence = ChannelPolicyEvidence::verifiedActive($policy);

        foreach (ChannelOperation::cases() as $operation) {
            $expected = in_array($operation, $expectedAllowed, true)
                ? ChannelPolicyDecision::Allow
                : ChannelPolicyDecision::Deny;

            self::assertSame($expected, $guard->decide($evidence, $operation), $operation->name);
        }
    }

    public static function editionCases(): iterable
    {
        $windows = [ChannelOperation::WindowsActivation, ChannelOperation::WindowsVerification];
        $android = [ChannelOperation::AndroidApi, ChannelOperation::AndroidOperationalApi];
        $ios = [ChannelOperation::IosApi, ChannelOperation::IosOperationalApi];

        yield 'Web Only' => [self::policy(SubscriptionEdition::WebOnly), [ChannelOperation::WebUi]];
        yield 'Desktop Only permits verification but not operational sync' => [
            self::policy(SubscriptionEdition::DesktopOnly), $windows,
        ];
        yield 'Mobile Only uses operational APIs without desktop sync' => [
            self::policy(SubscriptionEdition::MobileOnly), [...$android, ...$ios],
        ];
        yield 'Mobile Only iOS quota zero denies both iOS scopes' => [
            self::policy(SubscriptionEdition::MobileOnly, ['max_ios_devices' => 0]), $android,
        ];
        yield 'Mobile Only Android quota zero denies both Android scopes' => [
            self::policy(SubscriptionEdition::MobileOnly, ['max_android_devices' => 0]), $ios,
        ];
        yield 'All-in-One' => [self::policy(SubscriptionEdition::AllInOne), ChannelOperation::cases()];
        yield 'Custom independent sync off' => [
            self::policy(SubscriptionEdition::Custom, [
                'web' => false, 'desktop' => true, 'mobile' => true,
                'max_windows_devices' => 1, 'max_android_devices' => 1,
            ]),
            [...$windows, ...$android],
        ];
        yield 'Custom independent sync on' => [
            self::policy(SubscriptionEdition::Custom, [
                'web' => false, 'desktop' => true, 'mobile' => true,
                'desktop_cloud_sync' => true, 'max_windows_devices' => 1, 'max_ios_devices' => 1,
            ]),
            [...$windows, ...$ios, ChannelOperation::DesktopOperationalSync],
        ];
    }

    public function test_legacy_is_delegation_and_unverified_projected_policy_is_denied(): void
    {
        $guard = new ChannelPolicyGuard;

        foreach (ChannelOperation::cases() as $operation) {
            self::assertSame(ChannelPolicyDecision::DelegateLegacy, $guard->decide(ChannelPolicyEvidence::confirmedLegacy(), $operation));
            self::assertSame(ChannelPolicyDecision::Deny, $guard->decide(ChannelPolicyEvidence::projectedPolicyUnverified(), $operation));
        }
    }

    private static function policy(SubscriptionEdition $edition, array $override = []): EntitlementPolicy
    {
        $channels = $edition->fixedChannels() ?? [
            'web' => true, 'desktop' => false, 'mobile' => false, 'desktop_cloud_sync' => false,
        ];

        return EntitlementPolicy::fromArray(array_replace([
            'schema_version' => 1,
            'entitlement_version' => 5,
            'edition' => $edition->value,
            ...$channels,
            'max_active_users' => 4,
            'max_branches' => 1,
            'max_windows_devices' => $channels['desktop'] ? 1 : 0,
            'max_lan_terminals' => 0,
            'max_android_devices' => $channels['mobile'] ? 2 : 0,
            'max_ios_devices' => $channels['mobile'] ? 1 : 0,
            'offline_verification_seconds' => 0,
            'features' => [],
        ], $override));
    }
}
