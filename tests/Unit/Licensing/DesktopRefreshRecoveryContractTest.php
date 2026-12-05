<?php

namespace Tests\Unit\Licensing;

use App\Services\Licensing\DesktopRefreshDenialContract;
use App\Services\Licensing\DesktopRefreshRecoveryContract;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use DateTimeImmutable;
use Illuminate\Auth\AuthenticationException;
use InvalidArgumentException;
use Tests\TestCase;

final class DesktopRefreshRecoveryContractTest extends TestCase
{
    private const DEVICE = 'desktop-recovery-test';

    private DateTimeImmutable $now;

    private string $prior;

    private string $denial;

    private OfflineLeaseSigner $signer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = new DateTimeImmutable;
        $this->travelTo($this->now);
        $keys = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keys)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);
        $this->signer = app(OfflineLeaseSigner::class);
        $this->prior = $this->lease(['issued_at' => $this->now->getTimestamp() - 3000, 'expires_at' => $this->now->getTimestamp() - 1800]);
        $this->denial = $this->signer->sign(app(DesktopRefreshDenialContract::class)->payload(
            $this->prior, self::DEVICE, 'activation_revoked', 8, $this->now->modify('-20 minutes'),
        ));
    }

    public function test_recovery_binds_expired_denial_and_new_valid_lease_without_extending_it(): void
    {
        $next = $this->lease(['license_version' => 3]);
        $payload = app(DesktopRefreshRecoveryContract::class)->payload($this->prior, $this->denial, $next, self::DEVICE, 8, 9, $this->now);
        $token = $this->signer->sign($payload);
        self::assertSame($payload, app(SignedTokenVerifier::class)->verify($token, purpose: 'desktop_refresh_recovery'));
        self::assertSame(hash('sha256', $this->prior), $payload['denied_lease_sha256']);
        self::assertSame(hash('sha256', $this->denial), $payload['denial_sha256']);
        self::assertSame(hash('sha256', $next), $payload['replacement_lease_sha256']);
        self::assertSame(8, $payload['denial_revision']);
        self::assertSame(9, $payload['authority_revision']);
        self::assertSame($this->now->getTimestamp() + 300, $payload['expires_at']);

        $this->expectException(AuthenticationException::class);
        app(SignedTokenVerifier::class)->verify($token, purpose: 'offline_lease');
    }

    public function test_old_or_wrong_scope_lease_and_non_monotonic_authority_cannot_recover(): void
    {
        $contract = app(DesktopRefreshRecoveryContract::class);
        foreach ([
            [$this->lease(), self::DEVICE, 8, 8],
            [$this->lease(), self::DEVICE, 7, 9],
            [$this->lease(), 'another-device', 8, 9],
            [$this->lease(['activation_id' => 'another-activation']), self::DEVICE, 8, 9],
            [$this->lease(['tenant_id' => 'another-tenant']), self::DEVICE, 8, 9],
            [$this->lease(['license_version' => 1]), self::DEVICE, 8, 9],
            [$this->lease(['issued_at' => $this->now->getTimestamp() - 1200]), self::DEVICE, 8, 9],
            [$this->prior, self::DEVICE, 8, 9],
        ] as [$replacement, $device, $denialRevision, $recoveryRevision]) {
            try {
                $contract->payload($this->prior, $this->denial, $replacement, $device, $denialRevision, $recoveryRevision, $this->now);
                self::fail('A stale, wrong-scope, or unauthorized recovery was accepted.');
            } catch (AuthenticationException|InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_php_reproduces_the_shared_recovery_vector_byte_for_byte(): void
    {
        $raw = file_get_contents(__DIR__.'/../../Fixtures/licensing/desktop-refresh-recovery.v1.json');
        self::assertIsString($raw);
        $vector = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $seed = sodium_crypto_sign_seed_keypair(str_repeat("\x42", SODIUM_CRYPTO_SIGN_SEEDBYTES));
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($seed)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($seed)),
        ]);
        $now = new DateTimeImmutable('@'.$vector['now']);
        $deniedAt = new DateTimeImmutable('@'.$vector['first_verified_at']);
        $device = $vector['denied_lease_claims']['device_id'];
        $this->travelTo($now);

        self::assertSame($vector['public_key'], config('pharmacy.license.signing_public_key'));
        self::assertSame($vector['denied_lease'], $this->signer->sign($vector['denied_lease_claims']));
        self::assertSame($vector['replacement_lease'], $this->signer->sign($vector['replacement_lease_claims']));
        $denial = app(DesktopRefreshDenialContract::class)->payload(
            $vector['denied_lease'], $device, 'activation_revoked', 8, $deniedAt,
        );
        self::assertSame($vector['denial'], $this->signer->sign($denial));
        $proof = app(DesktopRefreshRecoveryContract::class)->payload(
            $vector['denied_lease'], $vector['denial'], $vector['replacement_lease'], $device, 8, 9, $now,
        );
        self::assertSame($vector['recovery'], $this->signer->sign($proof));
    }

    private function lease(array $overrides = []): string
    {
        return $this->signer->sign(array_replace([
            'v' => 1, 'purpose' => 'offline_lease', 'platform' => 'windows',
            'tenant_id' => 'tenant-fixture', 'subscription_id' => 'subscription-fixture',
            'license_id' => 'license-fixture', 'activation_id' => 'activation-fixture',
            'device_id' => self::DEVICE, 'license_version' => 2,
            'issued_at' => $this->now->getTimestamp() - 60, 'expires_at' => $this->now->getTimestamp() + 300,
        ], $overrides));
    }
}
