<?php

namespace Tests\Feature;

use App\Enums\SubscriptionStatus;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\PublishedLicenseEntitlement;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Licensing\StandaloneAdminGrantIssuer;
use App\Services\Subscriptions\EntitlementPolicy;
use Illuminate\Auth\AuthenticationException;
use Tests\TestCase;

final class StandaloneAdminGrantIssuerTest extends TestCase
{
    private int $now;

    private const DEVICE = 'fe000000-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = now()->getTimestamp();
        $keys = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keys)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);
    }

    public function test_standalone_bootstrap_proof_matches_the_exact_current_windows_lease(): void
    {
        $lease = $this->lease();
        $issuer = app(StandaloneAdminGrantIssuer::class);
        $token = $issuer->issue($this->policy(), $lease, 'activation-fixture', self::DEVICE, $this->now);
        $claims = app(SignedTokenVerifier::class)->verify($token, purpose: 'standalone_admin_bootstrap');
        self::assertSame(hash('sha256', $lease), $claims['lease_sha256']);
        self::assertSame('desktop_only', $claims['edition']);
        self::assertFalse($claims['desktop_cloud_sync']);
        self::assertSame($this->now + 600, $claims['expires_at']);
        self::assertSame(self::DEVICE, $claims['device_id']);

        if (getenv('DARMALTOON_EXPORT_STANDALONE_ADMIN_FIXTURE') === '1') {
            $root = getenv('RUNNER_TEMP');
            self::assertSame('true', getenv('GITHUB_ACTIONS'));
            self::assertSame('github-hosted', getenv('RUNNER_ENVIRONMENT'));
            self::assertIsString($root);
            self::assertStringStartsWith('/', $root);
            self::assertDirectoryExists($root);
            self::assertFalse(is_link($root));
            $file = fopen($root.'/darmaltoon-standalone-admin-vector.json', 'x');
            self::assertIsResource($file);
            try {
                $json = json_encode([
                    'public_key' => config('pharmacy.license.signing_public_key'),
                    'lease' => $lease,
                    'grant' => $token,
                    'trusted_now' => $this->now,
                ], JSON_THROW_ON_ERROR);
                self::assertSame(strlen($json), fwrite($file, $json));
            } finally {
                fclose($file);
            }
        }

        $shortLease = $this->lease(['expires_at' => $this->now + 45]);
        $shortGrant = $issuer->issue($this->policy(), $shortLease, 'activation-fixture', self::DEVICE, $this->now);
        self::assertSame($this->now + 45, app(SignedTokenVerifier::class)->verify($shortGrant)['expires_at']);
    }

    public function test_other_editions_suspensions_and_mismatched_or_expired_leases_never_receive_proof(): void
    {
        $issuer = app(StandaloneAdminGrantIssuer::class);
        $lease = $this->lease();
        foreach ([
            [$this->policy(web: true), $lease, self::DEVICE],
            [$this->policy(status: SubscriptionStatus::Suspended), $lease, self::DEVICE],
            [$this->policy(), $lease, 'other-device'],
            [$this->policy(), $this->lease(['tenant_id' => 'different-tenant']), self::DEVICE],
            [$this->policy(), $this->lease(['expires_at' => $this->now]), self::DEVICE],
        ] as [$policy, $token, $device]) {
            try {
                $issuer->issue($policy, $token, 'activation-fixture', $device, $this->now);
                self::fail('An ineligible bootstrap proof was issued.');
            } catch (AuthenticationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function policy(bool $web = false, SubscriptionStatus $status = SubscriptionStatus::Active): PublishedLicenseEntitlement
    {
        return new PublishedLicenseEntitlement(
            'tenant-fixture', 'sub-fixture', 'lic-fixture', 2, 1, $this->now - 120, $status, $this->now + 7200,
            EntitlementPolicy::fromArray([
                'schema_version' => 1, 'entitlement_version' => 1, 'edition' => $web ? 'web_only' : 'desktop_only',
                'web' => $web, 'desktop' => ! $web, 'mobile' => false, 'desktop_cloud_sync' => false,
                'max_active_users' => 1, 'max_branches' => 1, 'max_windows_devices' => $web ? 0 : 1,
                'max_lan_terminals' => 0, 'max_android_devices' => 0, 'max_ios_devices' => 0,
                'offline_verification_seconds' => $web ? 0 : 1200, 'features' => [],
            ]),
        );
    }

    private function lease(array $changes = []): string
    {
        return app(OfflineLeaseSigner::class)->sign(array_replace([
            'v' => 1, 'purpose' => 'offline_lease', 'platform' => 'windows', 'tenant_id' => 'tenant-fixture',
            'subscription_id' => 'sub-fixture', 'license_id' => 'lic-fixture', 'license_version' => 2,
            'activation_id' => 'activation-fixture', 'device_id' => self::DEVICE, 'plan_code' => 'fixture',
            'subscription_status' => 'active', 'issued_at' => $this->now - 60, 'expires_at' => $this->now + 3600,
        ], $changes));
    }
}
