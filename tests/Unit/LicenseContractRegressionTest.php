<?php

namespace Tests\Unit;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionStatus;
use App\Services\Licensing\ChannelOperation;
use App\Services\Licensing\ChannelPolicyDecision;
use App\Services\Licensing\ChannelPolicyEvidence;
use App\Services\Licensing\ChannelPolicyGuard;
use App\Services\Licensing\LicenseEntitlementClaims;
use App\Services\Licensing\LicenseEntitlementIssuer;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\PublishedLicenseEntitlement;
use App\Services\Licensing\RuntimeLicenseAction;
use App\Services\Licensing\RuntimeLicenseDecision;
use App\Services\Licensing\RuntimeLicenseEvidence;
use App\Services\Licensing\RuntimeLicenseGuard;
use App\Services\Licensing\RuntimeLicenseState;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedEntitlementPublication;
use DateTimeImmutable;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

final class LicenseContractRegressionTest extends TestCase
{
    private const ISSUED = 1_796_467_200;

    public function test_reviewed_and_activated_publication_matches_trial_claims_and_final_term_boundary(): void
    {
        $policy = $this->policy();
        $requested = $this->request($policy);
        $installed = $this->acknowledge($requested);
        $active = $installed->activate(3, $policy, $installed->digest, $installed->tenantQuotaCandidate());
        self::assertSame($policy, $active->activePolicy());

        $publication = new PublishedLicenseEntitlement(
            $active->tenantId, $active->subscriptionId, 'license-fixture', 2,
            $active->revision, self::ISSUED - 30, SubscriptionStatus::Trial,
            self::ISSUED + 900, $active->activePolicy(),
        );
        $claims = LicenseEntitlementClaims::forDevice($publication, 'activation-fixture', 'device-fixture', 'android', self::ISSUED);
        $signed = $this->signAndReadFixture($claims);
        self::assertSame($active->revision, $signed['entitlement_version']);
        self::assertSame($active->tenantId, $signed['tenant_id']);
        self::assertSame($active->subscriptionId, $signed['subscription_id']);
        self::assertSame($policy->toArray(), $signed['policy']);
        self::assertSame(self::ISSUED + 900, $signed['expires_at']);
        self::assertSame($signed['subscription_expires_at'], $signed['expires_at']);

        $verifiedPolicy = ChannelPolicyEvidence::verifiedActive(EntitlementPolicy::fromArray($signed['policy']));
        $channel = new ChannelPolicyGuard;
        self::assertSame(ChannelPolicyDecision::Allow, $channel->decide($verifiedPolicy, ChannelOperation::AndroidOperationalApi));
        self::assertSame(ChannelPolicyDecision::Deny, $channel->decide($verifiedPolicy, ChannelOperation::WebUi));
        self::assertSame(ChannelPolicyDecision::Deny, $channel->decide($verifiedPolicy, ChannelOperation::IosOperationalApi));

        $guard = new RuntimeLicenseGuard;
        $evidence = RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::from($signed['subscription_status']),
            $this->at($signed['subscription_expires_at']), $this->at($signed['expires_at']));
        $before = $guard->classify($evidence, $this->at($signed['expires_at'] - 1));
        $atEnd = $guard->classify($evidence, $this->at($signed['expires_at']));

        self::assertSame(RuntimeLicenseState::Valid, $before);
        self::assertSame(RuntimeLicenseDecision::Allow, $guard->decide($before, RuntimeLicenseAction::OperationalWrite, true, true));
        self::assertSame(RuntimeLicenseDecision::Deny, $guard->decide($before, RuntimeLicenseAction::OperationalWrite, true, false));
        self::assertSame(RuntimeLicenseState::ExpiredReadOnly, $atEnd);
        self::assertSame(RuntimeLicenseDecision::Allow, $guard->decide($atEnd, RuntimeLicenseAction::ViewReports, true, true));
        self::assertSame(RuntimeLicenseDecision::Deny, $guard->decide($atEnd, RuntimeLicenseAction::ViewReports, false, true));
        self::assertSame(RuntimeLicenseDecision::Deny, $guard->decide($atEnd, RuntimeLicenseAction::OperationalWrite, true, true));
    }

    public function test_staged_or_installed_shadow_policy_is_not_active_channel_evidence(): void
    {
        $requested = $this->request($this->policy());
        $installed = $this->acknowledge($requested);
        self::assertNull($requested->activePolicy());
        self::assertNull($installed->activePolicy());

        $guard = new ChannelPolicyGuard;
        self::assertSame(ChannelPolicyDecision::Deny, $guard->decide(
            ChannelPolicyEvidence::projectedPolicyUnverified(), ChannelOperation::AndroidOperationalApi,
        ));
    }

    public function test_trial_lease_cutoff_requires_verification_while_term_continues(): void
    {
        $policy = $this->policy();
        $installed = $this->acknowledge($this->request($policy));
        $active = $installed->activate(3, $policy, $installed->digest, $installed->tenantQuotaCandidate());
        $publication = new PublishedLicenseEntitlement(
            $active->tenantId, $active->subscriptionId, 'license-fixture', 2,
            $active->revision, self::ISSUED - 30, SubscriptionStatus::Trial,
            self::ISSUED + 200_000, $active->activePolicy(),
        );
        $claims = LicenseEntitlementClaims::forDevice($publication, 'activation-fixture', 'device-fixture', 'android', self::ISSUED);
        $payload = $claims->toArray();
        self::assertSame(self::ISSUED + 86_400, $payload['expires_at']);

        $guard = new RuntimeLicenseGuard;
        $evidence = RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::Trial,
            $this->at($payload['subscription_expires_at']), $this->at($payload['expires_at']));
        $atLeaseCutoff = $guard->classify($evidence, $this->at($payload['expires_at']));

        self::assertSame(RuntimeLicenseState::VerificationRequired, $atLeaseCutoff);
        self::assertSame(RuntimeLicenseDecision::Deny, $guard->decide($atLeaseCutoff, RuntimeLicenseAction::OperationalWrite, true, true));
        self::assertSame(RuntimeLicenseDecision::Allow, $guard->decide($atLeaseCutoff, RuntimeLicenseAction::VerifyOrRecover, true, true));
    }

    private function signAndReadFixture(LicenseEntitlementClaims $claims): array
    {
        $fixtureKey = sodium_crypto_sign_keypair();
        $original = Container::getInstance();
        $container = new Container;
        $container->instance('config', new Repository([
            'pharmacy' => ['license' => ['signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($fixtureKey))]],
        ]));
        Container::setInstance($container);
        try {
            $token = (new LicenseEntitlementIssuer(new OfflineLeaseSigner))->issue($claims);
        } finally {
            Container::setInstance($original);
        }

        [$version, $payload64, $signature64] = explode('.', $token);
        $payload = base64_decode(strtr($payload64, '-_', '+/'), true);
        $signature = base64_decode(strtr($signature64, '-_', '+/'), true);
        self::assertSame('v1', $version);
        self::assertNotFalse($payload);
        self::assertNotFalse($signature);
        self::assertTrue(sodium_crypto_sign_verify_detached($signature, $payload, sodium_crypto_sign_publickey($fixtureKey)));

        $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(LicenseEntitlementClaims::PURPOSE, $decoded['purpose']);
        self::assertSame($claims->toArray(), $decoded);

        return $decoded;
    }

    private function request(EntitlementPolicy $policy): HostedEntitlementPublication
    {
        $publication = '01J00000000000000000000001';
        $tenant = '01J00000000000000000000002';
        $subscription = '01J00000000000000000000003';

        return HostedEntitlementPublication::request($publication, $tenant, $subscription, 3, $policy,
            HostedEntitlementPublication::reviewDigest($publication, $tenant, $subscription, 3, $policy));
    }

    private function acknowledge(HostedEntitlementPublication $publication): HostedEntitlementPublication
    {
        return $publication->acknowledgeTenantInstallation($publication->publicationId,
            $publication->tenantId, $publication->subscriptionId, $publication->revision,
            $publication->digest, $publication->tenantQuotaCandidate());
    }

    private function at(int $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable('@'.$timestamp);
    }

    private function policy(): EntitlementPolicy
    {
        return EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 4, 'edition' => 'mobile_only',
            'web' => false, 'desktop' => false, 'mobile' => true, 'desktop_cloud_sync' => false,
            'max_active_users' => 5, 'max_branches' => 1, 'max_windows_devices' => 0,
            'max_lan_terminals' => 0, 'max_android_devices' => 2, 'max_ios_devices' => 0,
            'offline_verification_seconds' => 604_800, 'features' => ['reports', 'inventory'],
        ]);
    }
}
