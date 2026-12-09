<?php

namespace Tests\Unit;

use App\Enums\SubscriptionStatus;
use App\Services\Licensing\CentralDeviceQuotaRuntime;
use App\Services\Licensing\CentralDeviceQuotaSubject;
use App\Services\Licensing\CentralDeviceQuotaUnavailable;
use App\Services\Licensing\DeviceQuotaDecision;
use App\Services\Licensing\PublishedLicenseEntitlement;
use App\Services\Licensing\ReleasedDeviceQuotaReader;
use App\Services\Subscriptions\EntitlementPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class ReleasedDeviceQuotaReaderTest extends TestCase
{
    public function test_platform_inventory_counts_only_live_devices_for_the_exact_license(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['name' => 'central']);
        $connection->getSchemaBuilder()->create('license_activations', function (Blueprint $table): void {
            $table->id();
            $table->string('license_id');
            $table->string('device_id');
            $table->string('platform');
            $table->string('revoked_at')->nullable();
        });
        $connection->table('license_activations')->insert([
            ['license_id' => 'license-1', 'device_id' => 'android-1', 'platform' => 'android', 'revoked_at' => null],
            ['license_id' => 'license-1', 'device_id' => 'ios-1', 'platform' => 'ios', 'revoked_at' => null],
            ['license_id' => 'license-1', 'device_id' => 'ios-old', 'platform' => 'ios', 'revoked_at' => '2026-01-01'],
            ['license_id' => 'license-2', 'device_id' => 'android-other', 'platform' => 'android', 'revoked_at' => null],
        ]);
        $subject = new CentralDeviceQuotaSubject('tenant-1', 'sub-1', 'license-1', 1, 2);
        $active = new PublishedLicenseEntitlement('tenant-1', 'sub-1', 'license-1', 1, 2, 90, SubscriptionStatus::Active, 200, EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 2, 'edition' => 'custom',
            'web' => false, 'desktop' => false, 'mobile' => true, 'desktop_cloud_sync' => false,
            'max_active_users' => 3, 'max_branches' => 1, 'max_windows_devices' => 0,
            'max_lan_terminals' => 0, 'max_android_devices' => 2, 'max_ios_devices' => 1,
            'offline_verification_seconds' => 60, 'features' => [],
        ]));
        $runtime = new CentralDeviceQuotaRuntime(new ReleasedDeviceQuotaReader($connection, $active), true);

        $connection->transaction(function () use ($connection, $runtime, $subject): void {
            $decide = fn (string $device, string $platform): DeviceQuotaDecision => $runtime->evaluateLocked(
                $connection, $subject, $device, $platform, 100,
            );

            self::assertSame(DeviceQuotaDecision::Allowed, $decide('android-2', 'android'));
            self::assertSame(DeviceQuotaDecision::CapacityReached, $decide('ios-2', 'ios'));
            self::assertSame(DeviceQuotaDecision::CapacityReached, $decide('ios-old', 'ios'));
            self::assertSame(DeviceQuotaDecision::Allowed, $decide('ios-1', 'ios'));
            self::assertSame(DeviceQuotaDecision::ChannelDisabled, $decide('win-1', 'windows'));
            self::assertSame(DeviceQuotaDecision::ReassignmentRequired, $decide('ios-1', 'android'));

            $connection->table('license_activations')->where('device_id', 'ios-1')->update(['revoked_at' => '2026-01-02']);
            self::assertSame(DeviceQuotaDecision::Allowed, $decide('ios-old', 'ios'));

            $this->expectException(CentralDeviceQuotaUnavailable::class);
            $runtime->evaluateLocked(
                $connection, new CentralDeviceQuotaSubject('tenant-2', 'sub-1', 'license-1', 1, 2), 'ios-2', 'ios', 100,
            );
        });
    }
}
