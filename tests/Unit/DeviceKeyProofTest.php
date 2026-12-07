<?php

namespace Tests\Unit;

use App\Services\Licensing\DeviceChallengeConsumer;
use App\Services\Licensing\DeviceKeyChallenge;
use App\Services\Licensing\DeviceKeyProofVerifier;
use App\Services\Licensing\DeviceProofContext;
use App\Services\Licensing\DevicePublicKey;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DeviceKeyProofTest extends TestCase
{
    private const NOW = 1_796_467_200;

    public function test_ed25519_device_proof_requires_successful_atomic_consumption(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $key = DevicePublicKey::ed25519(sodium_crypto_sign_publickey($pair));
        $scope = $this->scope();
        $challenge = DeviceKeyChallenge::issue($scope, $key, self::NOW);
        $sig = sodium_crypto_sign_detached($challenge->signingPayload(), sodium_crypto_sign_secretkey($pair));
        $consumer = $this->createMock(DeviceChallengeConsumer::class);
        $consumer->expects(self::once())->method('consumeIfActive')->with($challenge, self::NOW)->willReturn(true);

        self::assertTrue((new DeviceKeyProofVerifier($consumer))->verifyAndConsume($challenge, $scope, $key, $sig, self::NOW));
    }

    public function test_p256_verifies_a_fixture_spki_key_and_der_signature(): void
    {
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($private);
        $details = openssl_pkey_get_details($private);
        self::assertNotFalse($details);
        $key = DevicePublicKey::ecdsaP256($details['key']);
        $scope = $this->scope();
        $challenge = DeviceKeyChallenge::issue($scope, $key, self::NOW);
        self::assertTrue(openssl_sign($challenge->signingPayload(), $signature, $private, OPENSSL_ALGO_SHA256));
        $consumer = $this->createMock(DeviceChallengeConsumer::class);
        $consumer->expects(self::once())->method('consumeIfActive')->with($challenge, self::NOW + 10)->willReturn(true);

        self::assertTrue((new DeviceKeyProofVerifier($consumer))->verifyAndConsume($challenge, $scope, $key, $signature, self::NOW + 10));
    }

    public function test_persisted_challenge_round_trip_and_scope_field_order_are_stable(): void
    {
        $key = DevicePublicKey::ed25519(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        $scope = $this->scope();
        $challenge = DeviceKeyChallenge::issue($scope, $key, self::NOW, 120);
        $saved = DeviceKeyChallenge::fromStorage($scope, DeviceKeyChallenge::VERSION, $challenge->id, $challenge->nonce,
            $key->algorithm, $key->fingerprint, self::NOW, self::NOW + 120);
        $payload = json_decode($saved->signingPayload(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($challenge->signingPayload(), $saved->signingPayload());
        self::assertSame('darmaltoon.device-proof', $payload['domain']);
        self::assertSame('refresh_entitlement', $payload['intent']);
        self::assertSame('tenant-fixture', $payload['tenant_id']);
        self::assertSame('activation-fixture', $payload['activation_id']);
        self::assertSame('device-fixture', $payload['device_id']);
        self::assertSame('windows', $payload['platform']);
        self::assertSame($key->fingerprint, $payload['key_fingerprint']);
        self::assertSame(self::NOW + 120, $payload['expires_at']);
    }

    public function test_expiry_is_exclusive_and_no_expired_proof_reaches_the_consumer(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $key = DevicePublicKey::ed25519(sodium_crypto_sign_publickey($pair));
        $scope = $this->scope();
        $challenge = DeviceKeyChallenge::issue($scope, $key, self::NOW);
        $sig = sodium_crypto_sign_detached($challenge->signingPayload(), sodium_crypto_sign_secretkey($pair));
        $consumer = $this->createMock(DeviceChallengeConsumer::class);
        $consumer->expects(self::never())->method('consumeIfActive');
        $verifier = new DeviceKeyProofVerifier($consumer);

        self::assertFalse($verifier->verifyAndConsume($challenge, $scope, $key, $sig, $challenge->expiresAt));
    }

    public function test_inactive_storage_result_is_not_authorization(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $key = DevicePublicKey::ed25519(sodium_crypto_sign_publickey($pair));
        $scope = $this->scope();
        $challenge = DeviceKeyChallenge::issue($scope, $key, self::NOW);
        $sig = sodium_crypto_sign_detached($challenge->signingPayload(), sodium_crypto_sign_secretkey($pair));
        $consumer = $this->createMock(DeviceChallengeConsumer::class);
        $consumer->expects(self::once())->method('consumeIfActive')->willReturn(false);

        self::assertFalse((new DeviceKeyProofVerifier($consumer))->verifyAndConsume($challenge, $scope, $key, $sig, self::NOW));
    }

    public function test_only_supported_intents_are_accepted(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DeviceProofContext('unknown', 'tenant-fixture', 'activation-fixture', 'device-fixture', 'windows');
    }

    private function scope(): DeviceProofContext
    {
        return new DeviceProofContext('refresh_entitlement', 'tenant-fixture', 'activation-fixture', 'device-fixture', 'windows');
    }
}
