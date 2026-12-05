<?php

namespace Tests\Unit;

use App\Enums\SubscriptionStatus;
use App\Services\Licensing\CentralDeviceQuotaEvidence;
use App\Services\Licensing\CentralDeviceQuotaReader;
use App\Services\Licensing\CentralDeviceQuotaRuntime;
use App\Services\Licensing\CentralDeviceQuotaSubject;
use App\Services\Licensing\CentralDeviceQuotaUnavailable;
use App\Services\Licensing\DeviceQuotaDecision;
use App\Services\Licensing\PublishedLicenseEntitlement;
use App\Services\Subscriptions\EntitlementPolicy;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CentralDeviceQuotaRuntimeTest extends TestCase
{
    public function test_default_off_never_calls_the_reader_or_inventory(): void
    {
        $reader = $this->createMock(CentralDeviceQuotaReader::class);
        $reader->expects(self::never())->method('readLocked');
        $reader->expects(self::never())->method('inventoryLocked');

        self::assertSame(DeviceQuotaDecision::Legacy, (new CentralDeviceQuotaRuntime($reader))->evaluateLocked(
            $this->connection('tenant'), self::subject(), 'device-fixture', 'windows', 100,
        ));
    }

    public function test_confirmed_legacy_without_active_pointer_delegates_without_inventory(): void
    {
        $connection = $this->connection('central');
        $subject = self::subject(null);
        $reader = $this->createMock(CentralDeviceQuotaReader::class);
        $reader->expects(self::once())->method('readLocked')->with($connection, $subject)->willReturn(CentralDeviceQuotaEvidence::confirmedLegacy());
        $reader->expects(self::never())->method('inventoryLocked');

        $result = $connection->transaction(fn (): DeviceQuotaDecision => (new CentralDeviceQuotaRuntime($reader, true))
            ->evaluateLocked($connection, $subject, 'device-fixture', 'ios', 100));

        self::assertSame(DeviceQuotaDecision::Legacy, $result);
    }

    public function test_active_policy_and_inventory_are_evaluated_in_one_central_transaction(): void
    {
        $connection = $this->connection('central');
        $subject = self::subject();
        $reader = $this->createMock(CentralDeviceQuotaReader::class);
        $reader->expects(self::once())->method('readLocked')->with($connection, $subject)->willReturnCallback(
            function (Connection $observed): CentralDeviceQuotaEvidence {
                self::assertSame(1, $observed->transactionLevel());

                return CentralDeviceQuotaEvidence::active(self::entitlement());
            }
        );
        $reader->expects(self::once())->method('inventoryLocked')->with($connection, $subject, 'device-fixture', 'ios')->willReturnCallback(
            function (Connection $observed): array {
                self::assertSame(1, $observed->transactionLevel());

                return ['existing_platform' => 'ios', 'existing_active' => false, 'active_requested_platform_count' => 1];
            }
        );

        $result = $connection->transaction(fn (): DeviceQuotaDecision => (new CentralDeviceQuotaRuntime($reader, true))
            ->evaluateLocked($connection, $subject, 'device-fixture', 'ios', 100));

        self::assertSame(DeviceQuotaDecision::CapacityReached, $result);
    }

    public function test_no_central_transaction_denies_before_reader(): void
    {
        $reader = $this->createMock(CentralDeviceQuotaReader::class);
        $reader->expects(self::never())->method('readLocked');
        $this->expectException(CentralDeviceQuotaUnavailable::class);

        (new CentralDeviceQuotaRuntime($reader, true))->evaluateLocked(
            $this->connection('central'), self::subject(), 'device-fixture', 'ios', 100,
        );
    }

    public function test_tenant_transaction_is_never_a_central_transaction(): void
    {
        $reader = $this->createMock(CentralDeviceQuotaReader::class);
        $reader->expects(self::never())->method('readLocked');
        $this->expectException(CentralDeviceQuotaUnavailable::class);

        $connection = $this->connection('tenant');
        $connection->transaction(fn (): DeviceQuotaDecision => (new CentralDeviceQuotaRuntime($reader, true))
            ->evaluateLocked($connection, self::subject(), 'device-fixture', 'ios', 100));
    }

    #[DataProvider('inconsistentEvidenceCases')]
    public function test_unavailable_or_wrong_evidence_never_falls_back(
        ?int $expectedRevision,
        CentralDeviceQuotaEvidence $evidence,
        int $now,
    ): void {
        $connection = $this->connection('central');
        $reader = $this->createMock(CentralDeviceQuotaReader::class);
        $reader->expects(self::once())->method('readLocked')->willReturn($evidence);
        $reader->expects(self::never())->method('inventoryLocked');
        $this->expectException(CentralDeviceQuotaUnavailable::class);

        $connection->transaction(fn (): DeviceQuotaDecision => (new CentralDeviceQuotaRuntime($reader, true))
            ->evaluateLocked($connection, self::subject($expectedRevision), 'device-fixture', 'ios', $now));
    }

    public static function inconsistentEvidenceCases(): iterable
    {
        yield 'unavailable, even without pointer' => [null, CentralDeviceQuotaEvidence::unavailable(), 100];
        yield 'no fallback after a projected revision' => [5, CentralDeviceQuotaEvidence::confirmedLegacy(), 100];
        yield 'active without authoritative pointer' => [null, CentralDeviceQuotaEvidence::active(self::entitlement()), 100];
        yield 'different active revision' => [6, CentralDeviceQuotaEvidence::active(self::entitlement()), 100];
        yield 'different tenant' => [5, CentralDeviceQuotaEvidence::active(self::entitlement(tenant: 'tenant-2')), 100];
        yield 'different subscription' => [5, CentralDeviceQuotaEvidence::active(self::entitlement(subscription: 'sub-2')), 100];
        yield 'different license' => [5, CentralDeviceQuotaEvidence::active(self::entitlement(license: 'license-2')), 100];
        yield 'different license edition version' => [5, CentralDeviceQuotaEvidence::active(self::entitlement(licenseVersion: 2)), 100];
        yield 'before publication' => [5, CentralDeviceQuotaEvidence::active(self::entitlement()), 89];
        yield 'exact expiry' => [5, CentralDeviceQuotaEvidence::active(self::entitlement()), 120];
        yield 'suspended contract' => [5, CentralDeviceQuotaEvidence::active(self::entitlement(status: SubscriptionStatus::Suspended)), 100];
    }

    private static function subject(?int $revision = 5): CentralDeviceQuotaSubject
    {
        return new CentralDeviceQuotaSubject('tenant-1', 'sub-1', 'license-1', 1, $revision);
    }

    private static function entitlement(
        string $tenant = 'tenant-1',
        string $subscription = 'sub-1',
        string $license = 'license-1',
        int $licenseVersion = 1,
        SubscriptionStatus $status = SubscriptionStatus::Active,
    ): PublishedLicenseEntitlement {
        return new PublishedLicenseEntitlement($tenant, $subscription, $license, $licenseVersion, 5, 90, $status, 120, EntitlementPolicy::fromArray([
            'schema_version' => 1,
            'entitlement_version' => 5,
            'edition' => 'all_in_one',
            'web' => true,
            'desktop' => true,
            'mobile' => true,
            'desktop_cloud_sync' => true,
            'max_active_users' => 4,
            'max_branches' => 1,
            'max_windows_devices' => 1,
            'max_lan_terminals' => 0,
            'max_android_devices' => 2,
            'max_ios_devices' => 1,
            'offline_verification_seconds' => 60,
            'features' => [],
        ]));
    }

    private function connection(string $name): SQLiteConnection
    {
        return new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['name' => $name]);
    }
}
