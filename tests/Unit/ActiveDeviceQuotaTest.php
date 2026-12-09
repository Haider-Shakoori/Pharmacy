<?php

namespace Tests\Unit;

use App\Services\Licensing\ActiveDeviceQuota;
use App\Services\Licensing\DeviceQuotaDecision;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ActiveDeviceQuotaTest extends TestCase
{
    public function test_absent_active_projection_leaves_legacy_untouched(): void
    {
        self::assertSame(DeviceQuotaDecision::Legacy, ActiveDeviceQuota::decide(
            ActiveDeviceQuota::fromActiveProjection(null), 'android', null, false, 99,
        ));
    }

    #[DataProvider('deviceTransitions')]
    public function test_explicit_active_projection_applies_independent_limits(
        string $requested,
        ?string $existing,
        bool $active,
        int $count,
        DeviceQuotaDecision $decision,
    ): void {
        $policy = ActiveDeviceQuota::fromActiveProjection($this->projection());

        self::assertSame(12, $policy->entitlementVersion);
        self::assertSame($decision, ActiveDeviceQuota::decide($policy, $requested, $existing, $active, $count));
    }

    public static function deviceTransitions(): iterable
    {
        yield 'Android has two slots' => ['android', null, false, 1, DeviceQuotaDecision::Allowed];
        yield 'Android at capacity' => ['android', null, false, 2, DeviceQuotaDecision::CapacityReached];
        yield 'iOS at capacity separately' => ['ios', null, false, 1, DeviceQuotaDecision::CapacityReached];
        yield 'iOS reactivation consumes capacity' => ['ios', 'ios', false, 1, DeviceQuotaDecision::CapacityReached];
        yield 'iOS reactivation has available slot' => ['ios', 'ios', false, 0, DeviceQuotaDecision::Allowed];
        yield 'existing Android can refresh above nonzero limit' => ['android', 'android', true, 5, DeviceQuotaDecision::Allowed];
        yield 'Windows disabled despite zero occupancy' => ['windows', null, false, 0, DeviceQuotaDecision::ChannelDisabled];
        yield 'same active installation cannot change platforms implicitly' => ['ios', 'android', true, 0, DeviceQuotaDecision::ReassignmentRequired];
        yield 'revoked device still needs an approved platform reassignment' => ['ios', 'android', false, 0, DeviceQuotaDecision::ReassignmentRequired];
    }

    #[DataProvider('invalidProjections')]
    public function test_non_active_or_malformed_projection_is_not_legacy(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);

        ActiveDeviceQuota::fromActiveProjection($this->projection($override));
    }

    public static function invalidProjections(): iterable
    {
        yield 'draft' => [['state' => 'staged']];
        yield 'schema' => [['schema_version' => 2]];
        yield 'revision' => [['entitlement_version' => 0]];
        yield 'negative' => [['max_ios_devices' => -1]];
        yield 'wrong type' => [['max_windows_devices' => '1']];
        yield 'arbitrary fields' => [['extra' => true]];
    }

    private function projection(array $override = []): string
    {
        return json_encode(array_replace([
            'schema_version' => 1,
            'state' => 'active',
            'entitlement_version' => 12,
            'max_windows_devices' => 0,
            'max_android_devices' => 2,
            'max_ios_devices' => 1,
        ], $override), JSON_THROW_ON_ERROR);
    }
}
