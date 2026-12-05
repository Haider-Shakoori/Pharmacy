<?php

namespace Tests\Unit;

use App\Enums\SubscriptionEdition;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\EntitlementResolver;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SubscriptionEntitlementsTest extends TestCase
{
    public static function editions(): array
    {
        return [
            'Desktop Only' => [SubscriptionEdition::DesktopOnly, [false, true, false, false], [1, 3, 0, 0]],
            'Web Only' => [SubscriptionEdition::WebOnly, [true, false, false, false], [0, 0, 0, 0]],
            'Mobile Only' => [SubscriptionEdition::MobileOnly, [false, false, true, false], [0, 0, 2, 1]],
            'All-in-One' => [SubscriptionEdition::AllInOne, [true, true, true, true], [2, 3, 2, 1]],
            'Custom' => [SubscriptionEdition::Custom, [true, true, false, true], [1, 0, 0, 0]],
        ];
    }

    #[DataProvider('editions')]
    public function test_validates_each_edition(
        SubscriptionEdition $edition,
        array $channels,
        array $devices,
    ): void {
        $input = self::contract($edition, $channels, $devices);
        $resolved = (new EntitlementResolver)->resolveSubscription(json_encode($input, JSON_THROW_ON_ERROR));

        self::assertSame($edition, $resolved->edition);
        self::assertSame($input, $resolved->toArray());
    }

    public function test_legacy_null_is_not_a_plan_default(): void
    {
        $resolver = new EntitlementResolver;
        $plan = self::contract(SubscriptionEdition::WebOnly, [true, false, false, false], [0, 0, 0, 0]);

        self::assertSame(SubscriptionEdition::WebOnly, $resolver->provisionSnapshot($plan)->edition);
        self::assertNull($resolver->resolveSubscription(null));
    }

    public function test_customer_overrides_are_snapshots_not_plan_edits(): void
    {
        $resolver = new EntitlementResolver;
        $plan = self::contract(SubscriptionEdition::AllInOne, [true, true, true, true], [1, 2, 3, 4]);
        $customerA = $resolver->provisionSnapshot($plan, ['max_active_users' => 8, 'max_ios_devices' => 1]);
        $customerB = $resolver->provisionSnapshot($plan);

        self::assertSame(8, $customerA->toArray()['max_active_users']);
        self::assertSame(1, $customerA->toArray()['max_ios_devices']);
        self::assertSame(5, $customerB->toArray()['max_active_users']);
        self::assertSame(4, $customerB->toArray()['max_ios_devices']);
        self::assertSame(5, $plan['max_active_users']);

        $plan['max_active_users'] = 30;
        self::assertSame(8, $resolver->resolveSubscription($customerA->toArray())->toArray()['max_active_users']);
    }

    public function test_provisioning_overrides_cannot_set_revision(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new EntitlementResolver)->provisionSnapshot(
            self::contract(SubscriptionEdition::WebOnly, [true, false, false, false], [0, 0, 0, 0]),
            ['entitlement_version' => 99],
        );
    }

    public function test_zero_extra_branches_and_one_mobile_platform_are_supported(): void
    {
        $mobile = self::contract(SubscriptionEdition::MobileOnly, [false, false, true, false], [0, 0, 0, 1]);
        $policy = EntitlementPolicy::fromArray(array_replace($mobile, ['max_branches' => 0]));

        self::assertSame(0, $policy->toArray()['max_branches']);
        self::assertSame(0, $policy->toArray()['max_android_devices']);
        self::assertSame(1, $policy->toArray()['max_ios_devices']);
    }

    public static function incompatiblePolicies(): array
    {
        $desktop = self::contract(SubscriptionEdition::DesktopOnly, [false, true, false, false], [1, 3, 0, 0]);
        $mobile = self::contract(SubscriptionEdition::MobileOnly, [false, false, true, false], [0, 0, 1, 2]);
        $custom = self::contract(SubscriptionEdition::Custom, [true, false, false, false], [0, 0, 0, 0]);

        $allInOne = self::contract(SubscriptionEdition::AllInOne, [true, true, true, true], [1, 0, 1, 1]);

        return [
            'desktop cannot activate web' => [array_replace($desktop, ['web' => true])],
            'desktop only cannot replicate' => [array_replace($desktop, ['desktop_cloud_sync' => true])],
            'custom needs a channel' => [array_replace($custom, ['web' => false])],
            'no replication without desktop' => [array_replace($custom, ['desktop_cloud_sync' => true])],
            'no replication without a cloud channel' => [array_replace($desktop, ['edition' => 'custom', 'desktop_cloud_sync' => true])],
            'desktop needs Windows capacity' => [array_replace($desktop, ['max_windows_devices' => 0])],
            'LAN capacity requires desktop' => [array_replace($mobile, ['max_lan_terminals' => 1])],
            'mobile needs device capacity' => [array_replace($mobile, ['max_android_devices' => 0, 'max_ios_devices' => 0])],
            'all-in-one requires Android' => [array_replace($allInOne, ['max_android_devices' => 0])],
            'all-in-one requires iOS' => [array_replace($allInOne, ['max_ios_devices' => 0])],
            'web cannot grant iOS capacity' => [array_replace($custom, ['max_ios_devices' => 1])],
            'users must include an owner slot' => [array_replace($desktop, ['max_active_users' => 0])],
            'branches cannot be negative' => [array_replace($custom, ['max_branches' => -1])],
            'string booleans are invalid' => [array_replace($custom, ['web' => 'true'])],
            'numeric strings are invalid' => [array_replace($custom, ['max_active_users' => '3'])],
            'unrecognized extra claims' => [array_replace($custom, ['other' => true])],
            'duplicate feature claims' => [array_replace($custom, ['features' => ['labels', 'labels']])],
            'invalid feature id' => [array_replace($custom, ['features' => ['Invalid Feature']])],
            'unknown schema version' => [array_replace($custom, ['schema_version' => 2])],
            'lease exceeds paid cap' => [array_replace($desktop, ['offline_verification_seconds' => 604801])],
            'web has no offline lease' => [array_replace($custom, ['offline_verification_seconds' => 1])],
        ];
    }

    #[DataProvider('incompatiblePolicies')]
    public function test_rejects_an_invalid_contract(array $contract): void
    {
        $this->expectException(InvalidArgumentException::class);

        EntitlementPolicy::fromArray($contract);
    }

    public static function invalidStoredDocuments(): array
    {
        return [['null'], ['{}'], ['[]'], ['not-json'], ['123']];
    }

    #[DataProvider('invalidStoredDocuments')]
    public function test_invalid_storage_is_not_treated_as_legacy(string $snapshot): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new EntitlementResolver)->resolveSubscription($snapshot);
    }

    private static function contract(SubscriptionEdition $edition, array $channel, array $devices): array
    {
        return [
            'schema_version' => 1,
            'entitlement_version' => 1,
            'edition' => $edition->value,
            'web' => $channel[0],
            'desktop' => $channel[1],
            'mobile' => $channel[2],
            'desktop_cloud_sync' => $channel[3],
            'max_active_users' => 5,
            'max_branches' => 1,
            'max_windows_devices' => $devices[0],
            'max_lan_terminals' => $devices[1],
            'max_android_devices' => $devices[2],
            'max_ios_devices' => $devices[3],
            'offline_verification_seconds' => $channel[1] || $channel[2] ? 86400 : 0,
            'features' => ['labels', 'reports'],
        ];
    }
}
