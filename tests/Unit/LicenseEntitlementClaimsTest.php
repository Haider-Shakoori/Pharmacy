<?php

namespace Tests\Unit;

use App\Enums\SubscriptionStatus;
use App\Services\Licensing\LicenseEntitlementClaims;
use App\Services\Licensing\LicenseEntitlementIssuer;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\PublishedLicenseEntitlement;
use App\Services\Subscriptions\EntitlementPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LicenseEntitlementClaimsTest extends TestCase
{
    private const NOW = 1_796_467_200;

    public function test_trial_is_capped_at_twenty_four_hours_and_paid_at_seven_days(): void
    {
        $trial = $this->claims($this->published(status: SubscriptionStatus::Trial));
        $paid = $this->claims($this->published());

        self::assertSame(self::NOW + 86_400, $trial['expires_at']);
        self::assertSame(self::NOW + 604_800, $paid['expires_at']);
        self::assertSame('trial', $trial['subscription_status']);
        self::assertSame('active', $paid['subscription_status']);
    }

    public function test_term_end_and_shorter_offline_allowance_take_precedence(): void
    {
        $nearExpiry = $this->claims($this->published(subscriptionExpiresAt: self::NOW + 420));
        $shortAllowance = $this->claims($this->published(offlineSeconds: 900));

        self::assertSame(self::NOW + 420, $nearExpiry['expires_at']);
        self::assertSame(self::NOW + 900, $shortAllowance['expires_at']);
        self::assertSame(self::NOW + 420, $nearExpiry['subscription_expires_at']);
    }

    public function test_publication_identity_and_policy_are_forwarded_as_one_canonical_claim_set(): void
    {
        $published = $this->published();
        $claims = LicenseEntitlementClaims::forDevice($published, 'activation-123', 'device-123', 'android', self::NOW);
        $signer = $this->createMock(OfflineLeaseSigner::class);
        $signer->expects(self::once())->method('sign')->with($claims->toArray())->willReturn('fixture-envelope');

        $payload = $claims->toArray();
        self::assertSame('license_entitlements', $payload['purpose']);
        self::assertSame('tenant-123', $payload['tenant_id']);
        self::assertSame('subscription-123', $payload['subscription_id']);
        self::assertSame('license-123', $payload['license_id']);
        self::assertSame('activation-123', $payload['activation_id']);
        self::assertSame('device-123', $payload['device_id']);
        self::assertSame(4, $payload['license_version']);
        self::assertSame(7, $payload['entitlement_version']);
        self::assertSame(['inventory', 'reports'], $payload['policy']['features']);
        self::assertSame('fixture-envelope', (new LicenseEntitlementIssuer($signer))->issue($claims));
    }

    public function test_disabled_platform_is_not_issued_a_lease(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LicenseEntitlementClaims::forDevice($this->published(), 'activation-123', 'device-123', 'ios', self::NOW);
    }

    public function test_suspended_subscription_is_not_issued_a_lease(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->claims($this->published(status: SubscriptionStatus::Suspended));
    }

    public function test_subscription_cutoff_is_exclusive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->claims($this->published(subscriptionExpiresAt: self::NOW));
    }

    public function test_policy_revision_must_match_publication(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->published(revision: 8);
    }

    public function test_policy_with_no_offline_allowance_cannot_receive_a_lease(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->claims($this->published(offlineSeconds: 0));
    }

    public function test_nonempty_activation_identity_is_required(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LicenseEntitlementClaims::forDevice($this->published(), '', 'device-123', 'android', self::NOW);
    }

    public function test_too_large_envelope_cannot_be_returned(): void
    {
        $claims = LicenseEntitlementClaims::forDevice($this->published(), 'activation-123', 'device-123', 'android', self::NOW);
        $signer = $this->createStub(OfflineLeaseSigner::class);
        $signer->method('sign')->willReturn(str_repeat('x', 8193));

        $this->expectException(RuntimeException::class);

        (new LicenseEntitlementIssuer($signer))->issue($claims);
    }

    private function claims(PublishedLicenseEntitlement $published): array
    {
        return LicenseEntitlementClaims::forDevice($published, 'activation-123', 'device-123', 'android', self::NOW)->toArray();
    }

    private function published(
        SubscriptionStatus $status = SubscriptionStatus::Active,
        int $offlineSeconds = 604_800,
        int $subscriptionExpiresAt = self::NOW + 1_209_600,
        int $revision = 7,
    ): PublishedLicenseEntitlement {
        return new PublishedLicenseEntitlement(
            tenantId: 'tenant-123',
            subscriptionId: 'subscription-123',
            licenseId: 'license-123',
            licenseVersion: 4,
            publishedVersion: $revision,
            publishedAt: self::NOW - 120,
            status: $status,
            subscriptionExpiresAt: $subscriptionExpiresAt,
            policy: EntitlementPolicy::fromArray([
                'schema_version' => 1,
                'entitlement_version' => 7,
                'edition' => 'mobile_only',
                'web' => false,
                'desktop' => false,
                'mobile' => true,
                'desktop_cloud_sync' => false,
                'max_active_users' => 8,
                'max_branches' => 2,
                'max_windows_devices' => 0,
                'max_lan_terminals' => 0,
                'max_android_devices' => 5,
                'max_ios_devices' => 0,
                'offline_verification_seconds' => $offlineSeconds,
                'features' => ['reports', 'inventory'],
            ]),
        );
    }
}
