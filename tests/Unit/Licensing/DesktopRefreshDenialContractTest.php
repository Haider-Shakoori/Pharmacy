<?php

namespace Tests\Unit\Licensing;

use App\Services\Licensing\DesktopRefreshDenialContract;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use DateTimeImmutable;
use Illuminate\Auth\AuthenticationException;
use InvalidArgumentException;
use Tests\TestCase;

final class DesktopRefreshDenialContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $testKeys = sodium_crypto_sign_seed_keypair(str_repeat("\x42", SODIUM_CRYPTO_SIGN_SEEDBYTES));
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($testKeys)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($testKeys)),
        ]);
    }

    public function test_uses_exact_signed_lease_bytes_and_separate_denial_purpose(): void
    {
        $now = new DateTimeImmutable;
        $lease = $this->lease($now);
        $contract = app(DesktopRefreshDenialContract::class);
        $payload = $contract->payload($lease, 'device-fixture', 'activation_revoked', 3, $now);
        $token = app(OfflineLeaseSigner::class)->sign($payload);

        self::assertSame([
            'v' => 1, 'purpose' => 'desktop_refresh_denial', 'platform' => 'windows',
            'tenant_id' => 'tenant-fixture', 'subscription_id' => 'subscription-fixture',
            'license_id' => 'license-fixture', 'activation_id' => 'activation-fixture', 'device_id' => 'device-fixture',
            'license_version' => 2, 'lease_sha256' => hash('sha256', $lease), 'reason' => 'activation_revoked',
            'authority_revision' => 3, 'issued_at' => $now->getTimestamp(), 'expires_at' => $now->getTimestamp() + 900,
        ], app(SignedTokenVerifier::class)->verify($token, purpose: 'desktop_refresh_denial'));

        $otherLease = $this->lease($now, ['issued_at' => $now->getTimestamp() - 121]);
        self::assertNotSame($payload['lease_sha256'], $contract->payload($otherLease, 'device-fixture', 'activation_revoked', 3, $now)['lease_sha256']);

        $this->expectException(AuthenticationException::class);
        app(SignedTokenVerifier::class)->verify($token, purpose: 'offline_lease');
    }

    public function test_refuses_incorrect_scope_and_non_authoritative_reason(): void
    {
        $now = new DateTimeImmutable;
        $contract = app(DesktopRefreshDenialContract::class);
        foreach ([
            [$this->lease($now), 'wrong-device', 'activation_revoked', 1],
            [$this->lease($now), 'device-fixture', 'http_401', 1],
            [$this->lease($now), 'device-fixture', 'license_revoked', 0],
            [$this->lease($now, ['platform' => 'android']), 'device-fixture', 'license_revoked', 1],
        ] as [$lease, $device, $reason, $revision]) {
            $caught = false;
            try {
                $contract->payload($lease, $device, $reason, $revision, $now);
            } catch (InvalidArgumentException) {
                $caught = true;
            }
            self::assertTrue($caught, 'Invalid scope or denial reason was accepted.');
        }
    }

    public function test_shared_vector_matches_php_signer_bytes(): void
    {
        $raw = file_get_contents(__DIR__.'/../../Fixtures/licensing/desktop-refresh-denial.v1.json');
        self::assertIsString($raw);
        $vector = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $now = new DateTimeImmutable('@'.$vector['now']);
        $this->travelTo($now);
        self::assertSame($vector['public_key'], config('pharmacy.license.signing_public_key'));
        $signer = app(OfflineLeaseSigner::class);
        self::assertSame($vector['lease'], $signer->sign($vector['lease_claims']));
        $payload = app(DesktopRefreshDenialContract::class)->payload(
            $vector['lease'], $vector['lease_claims']['device_id'], 'activation_revoked', 3, $now,
        );
        self::assertSame($vector['denial'], $signer->sign($payload));
    }

    private function lease(DateTimeImmutable $now, array $overrides = []): string
    {
        return app(OfflineLeaseSigner::class)->sign(array_replace([
            'v' => 1, 'purpose' => 'offline_lease', 'platform' => 'windows',
            'tenant_id' => 'tenant-fixture', 'subscription_id' => 'subscription-fixture',
            'license_id' => 'license-fixture', 'activation_id' => 'activation-fixture', 'device_id' => 'device-fixture',
            'license_version' => 2, 'issued_at' => $now->getTimestamp() - 120, 'expires_at' => $now->getTimestamp() - 1,
        ], $overrides));
    }
}
