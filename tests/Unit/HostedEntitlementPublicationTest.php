<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\EntitlementPublicationState;
use App\Services\Subscriptions\HostedEntitlementPublication;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class HostedEntitlementPublicationTest extends TestCase
{
    private const PUBLICATION = '01J00000000000000000000001';

    private const TENANT = '01J00000000000000000000002';

    private const SUBSCRIPTION = '01J00000000000000000000003';

    public function test_exact_review_and_both_commits_are_required_before_policy_is_available(): void
    {
        $policy = $this->policy();
        $requested = $this->request($policy);
        self::assertNull($requested->activePolicy());
        self::assertSame(EntitlementPublicationState::Requested, $requested->state);

        $candidate = $requested->tenantQuotaCandidate();
        self::assertSame([
            'schema_version' => 1,
            'entitlement_version' => 2,
            'max_active_users' => 5,
            'max_branches' => 2,
        ], json_decode($candidate, true, flags: JSON_THROW_ON_ERROR));

        $installed = $this->acknowledge($requested);
        self::assertNull($installed->activePolicy());
        self::assertSame(EntitlementPublicationState::TenantInstalled, $installed->state);
        self::assertSame($installed, $this->acknowledge($installed));

        $active = $installed->activate(1, $policy, $installed->digest, $installed->tenantQuotaCandidate());
        self::assertSame(EntitlementPublicationState::Active, $active->state);
        self::assertSame($policy, $active->activePolicy());
        self::assertSame($requested->digest, $active->digest);
        self::assertSame(EntitlementPublicationState::Requested, $requested->state);
    }

    public function test_unreviewed_change_cannot_be_requested(): void
    {
        $digest = $this->review($this->policy());

        $this->expectException(InvalidArgumentException::class);
        HostedEntitlementPublication::request(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 1, $this->policy(users: 6), $digest);
    }

    public function test_acknowledgement_must_match_the_tenant_even_with_same_revision(): void
    {
        $publication = $this->request($this->policy());

        $this->expectException(InvalidArgumentException::class);
        $publication->acknowledgeTenantInstallation(
            self::PUBLICATION, self::SUBSCRIPTION, self::SUBSCRIPTION, 2, $publication->digest, $publication->tenantQuotaCandidate(),
        );
    }

    public function test_acknowledgement_must_match_exact_quota_document(): void
    {
        $publication = $this->request($this->policy());

        $this->expectException(InvalidArgumentException::class);
        $publication->acknowledgeTenantInstallation(
            self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 2, $publication->digest, '{}',
        );
    }

    public function test_stale_predecessor_is_rejected_at_activation(): void
    {
        $installed = $this->acknowledge($this->request($this->policy()));

        $this->expectException(InvalidArgumentException::class);
        $installed->activate(2, $this->policy(), $installed->digest, $installed->tenantQuotaCandidate());
    }

    public function test_changed_staged_contract_is_rejected_at_activation(): void
    {
        $installed = $this->acknowledge($this->request($this->policy()));

        $this->expectException(InvalidArgumentException::class);
        $installed->activate(1, $this->policy(users: 8), $installed->digest, $installed->tenantQuotaCandidate());
    }

    public function test_activation_cannot_use_a_non_effective_tenant_publication(): void
    {
        $installed = $this->acknowledge($this->request($this->policy()));

        $this->expectException(InvalidArgumentException::class);
        $installed->activate(1, $this->policy(), str_repeat('0', 64), $installed->tenantQuotaCandidate());
    }

    public function test_matching_digest_alone_cannot_confirm_effective_quota(): void
    {
        $installed = $this->acknowledge($this->request($this->policy()));

        $this->expectException(InvalidArgumentException::class);
        $installed->activate(1, $this->policy(), $installed->digest, '{}');
    }

    public function test_failed_candidate_never_grants_policy_access(): void
    {
        $policy = $this->policy();
        $requested = $this->request($policy);
        $failed = $requested->fail();
        self::assertSame(EntitlementPublicationState::Failed, $failed->state);
        self::assertNull($failed->activePolicy());
        self::assertSame($failed, $failed->fail());

        $this->expectException(LogicException::class);
        $failed->activate(1, $policy, $failed->digest, '{}');
    }

    public function test_requested_candidate_cannot_skip_the_install_step(): void
    {
        $policy = $this->policy();
        $publication = $this->request($policy);

        $this->expectException(LogicException::class);
        $publication->activate(1, $policy, $publication->digest, $publication->tenantQuotaCandidate());
    }

    private function policy(int $users = 5): EntitlementPolicy
    {
        return EntitlementPolicy::fromArray([
            'schema_version' => 1,
            'entitlement_version' => 2,
            'edition' => 'web_only',
            'web' => true,
            'desktop' => false,
            'mobile' => false,
            'desktop_cloud_sync' => false,
            'max_active_users' => $users,
            'max_branches' => 2,
            'max_windows_devices' => 0,
            'max_lan_terminals' => 0,
            'max_android_devices' => 0,
            'max_ios_devices' => 0,
            'offline_verification_seconds' => 0,
            'features' => [],
        ]);
    }

    private function review(EntitlementPolicy $policy): string
    {
        return HostedEntitlementPublication::reviewDigest(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 1, $policy);
    }

    private function request(EntitlementPolicy $policy): HostedEntitlementPublication
    {
        return HostedEntitlementPublication::request(self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 1, $policy, $this->review($policy));
    }

    private function acknowledge(HostedEntitlementPublication $publication): HostedEntitlementPublication
    {
        return $publication->acknowledgeTenantInstallation(
            self::PUBLICATION, self::TENANT, self::SUBSCRIPTION, 2, $publication->digest, $publication->tenantQuotaCandidate(),
        );
    }
}
