<?php

namespace Tests\Feature;

use App\Enums\EntitlementChannel;
use App\Enums\SubscriptionEdition;
use App\Enums\SubscriptionStatus;
use App\Services\Licensing\ActiveLicenseEntitlementVerifier;
use App\Services\Licensing\LicenseEntitlementClaims;
use App\Services\Licensing\LicenseEntitlementIssuer;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\PublishedLicenseEntitlement;
use App\Services\Subscriptions\EntitlementPolicy;
use Illuminate\Auth\AuthenticationException;
use Tests\TestCase;

final class ActiveLicenseEntitlementVerifierTest extends TestCase
{
    private int $now;

    private string $secretKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = now()->getTimestamp();
        $keys = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($keys);
        config([
            'pharmacy.license.signing_private_key' => base64_encode($this->secretKey),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);
    }

    public function test_only_exact_current_device_channel_and_live_policy_are_accepted(): void
    {
        $current = $this->policy();
        $claims = $this->claims($current);
        $token = app(LicenseEntitlementIssuer::class)->issue($claims);
        $verifier = app(ActiveLicenseEntitlementVerifier::class);
        $allowed = $verifier->verify($token, $current, 'activation-a', 'device-a', 'android', $this->now);
        self::assertSame($claims->toArray(), $allowed->toArray());

        $rejected = [
            fn () => $verifier->verify($token, $this->policy(version: 2), 'activation-a', 'device-a', 'android', $this->now),
            fn () => $verifier->verify($token, $this->policy(status: SubscriptionStatus::Suspended), 'activation-a', 'device-a', 'android', $this->now),
            fn () => $verifier->verify($token, $this->policy(tenant: 'tenant-b'), 'activation-a', 'device-a', 'android', $this->now),
            fn () => $verifier->verify($token, $this->policy(iosOnly: true), 'activation-a', 'device-a', 'android', $this->now),
            fn () => $verifier->verify($token, $current, 'activation-b', 'device-a', 'android', $this->now),
            fn () => $verifier->verify($token, $current, 'activation-a', 'device-b', 'android', $this->now),
            fn () => $verifier->verify($token, $current, 'activation-a', 'device-a', 'ios', $this->now),
            fn () => $verifier->verify($token, $current, 'activation-a', 'device-a', 'android', $claims->toArray()['expires_at']),
        ];

        foreach ($rejected as $attempt) {
            $this->assertDenied($attempt);
        }

        $ios = $this->policy(iosOnly: true);
        $iosToken = app(LicenseEntitlementIssuer::class)->issue($this->claims($ios, 'ios'));
        self::assertSame('ios', $verifier->verify($iosToken, $ios, 'activation-a', 'device-a', 'ios', $this->now)->toArray()['platform']);
    }

    public function test_even_a_signed_envelope_cannot_add_privileges_or_ambiguous_claims(): void
    {
        $current = $this->policy();
        $expected = $this->claims($current)->toArray();
        $different = $expected;
        $different['policy']['max_active_users'] = 99;
        $payload = json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $extraDuplicate = '{"device_id":"other",'.substr($payload, 1);
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $signedDuplicate = 'v1.'.$encode($extraDuplicate).'.'.$encode(sodium_crypto_sign_detached($extraDuplicate, $this->secretKey));
        $signer = app(OfflineLeaseSigner::class);
        $verifier = app(ActiveLicenseEntitlementVerifier::class);

        foreach ([
            $signer->sign($different),
            $signer->sign([...$expected, 'extra' => 'unexpected']),
            $signer->sign(array_replace($expected, ['purpose' => 'mobile_access'])),
            $signer->sign(array_replace($expected, ['expires_at' => $expected['expires_at'] + 60])),
            $signedDuplicate,
        ] as $token) {
            $this->assertDenied(fn () => $verifier->verify($token, $current, 'activation-a', 'device-a', 'android', $this->now));
        }
    }

    public function test_key_bound_token_requires_the_exact_trusted_fingerprint(): void
    {
        $policy = $this->policy();
        $fingerprint = str_repeat('a', 64);
        $claims = LicenseEntitlementClaims::forDevice($policy, 'activation-a', 'device-a', 'android', $this->now, $fingerprint);
        $token = app(LicenseEntitlementIssuer::class)->issue($claims);
        $verifier = app(ActiveLicenseEntitlementVerifier::class);
        self::assertSame($claims->toArray(), $verifier->verify($token, $policy, 'activation-a', 'device-a', 'android', $this->now, $fingerprint)->toArray());
        $this->assertDenied(fn () => $verifier->verify($token, $policy, 'activation-a', 'device-a', 'android', $this->now));
        $this->assertDenied(fn () => $verifier->verify($token, $policy, 'activation-a', 'device-a', 'android', $this->now, str_repeat('b', 64)));
        $legacy = app(LicenseEntitlementIssuer::class)->issue($this->claims($policy));
        $this->assertDenied(fn () => $verifier->verify($legacy, $policy, 'activation-a', 'device-a', 'android', $this->now, $fingerprint));
    }

    public function test_editions_have_an_explicit_application_and_sync_matrix(): void
    {
        $matrix = [
            'desktop_only' => [[false, true, false, false], [1, 2, 0, 0], ['windows', 'lan_terminal']],
            'web_only' => [[true, false, false, false], [0, 0, 0, 0], ['web']],
            'mobile_only' => [[false, false, true, false], [0, 0, 0, 1], ['ios']],
            'all_in_one' => [[true, true, true, true], [1, 2, 1, 1], ['web', 'windows', 'android', 'ios', 'desktop_cloud_sync', 'lan_terminal']],
            'custom' => [[true, true, true, false], [1, 0, 1, 0], ['web', 'windows', 'android']],
        ];

        foreach (SubscriptionEdition::cases() as $edition) {
            [$flags, $limits, $allowed] = $matrix[$edition->value];
            $policy = EntitlementPolicy::fromArray([
                'schema_version' => 1,
                'entitlement_version' => 1,
                'edition' => $edition->value,
                ...array_combine(['web', 'desktop', 'mobile', 'desktop_cloud_sync'], $flags),
                'max_active_users' => 5,
                'max_branches' => 1,
                ...array_combine(['max_windows_devices', 'max_lan_terminals', 'max_android_devices', 'max_ios_devices'], $limits),
                'offline_verification_seconds' => 0,
                'features' => [],
            ]);
            foreach (EntitlementChannel::cases() as $channel) {
                self::assertSame(in_array($channel->value, $allowed, true), $policy->allowsChannel($channel), $edition->value.':'.$channel->value);
            }
        }
    }

    private function assertDenied(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('An entitlement was accepted outside its current authorized scope.');
        } catch (AuthenticationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function claims(PublishedLicenseEntitlement $policy, string $platform = 'android'): LicenseEntitlementClaims
    {
        return LicenseEntitlementClaims::forDevice($policy, 'activation-a', 'device-a', $platform, $this->now);
    }

    private function policy(
        int $version = 1,
        SubscriptionStatus $status = SubscriptionStatus::Active,
        string $tenant = 'tenant-a',
        bool $iosOnly = false,
    ): PublishedLicenseEntitlement {
        return new PublishedLicenseEntitlement(
            $tenant, 'subscription-a', 'license-a', 1, $version, $this->now - 10, $status, $this->now + 7200,
            EntitlementPolicy::fromArray([
                'schema_version' => 1,
                'entitlement_version' => $version,
                'edition' => 'mobile_only',
                'web' => false,
                'desktop' => false,
                'mobile' => true,
                'desktop_cloud_sync' => false,
                'max_active_users' => 5,
                'max_branches' => 1,
                'max_windows_devices' => 0,
                'max_lan_terminals' => 0,
                'max_android_devices' => $iosOnly ? 0 : 2,
                'max_ios_devices' => $iosOnly ? 2 : 0,
                'offline_verification_seconds' => 1800,
                'features' => ['inventory'],
            ]),
        );
    }
}
