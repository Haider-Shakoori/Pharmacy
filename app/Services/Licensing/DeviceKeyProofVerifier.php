<?php

namespace App\Services\Licensing;

final readonly class DeviceKeyProofVerifier
{
    public function __construct(private DeviceChallengeConsumer $consumer) {}

    /**
     * Context and expected public key must be authorized server state, not
     * client-selected values. The caller must retain existing credential,
     * license status, activation, and revocation checks.
     */
    public function verifyAndConsume(
        DeviceKeyChallenge $challenge,
        DeviceProofContext $expectedContext,
        DevicePublicKey $expectedKey,
        string $rawSignature,
        int $now,
    ): bool {
        if ($challenge->context->toArray() !== $expectedContext->toArray() || $now < $challenge->issuedAt || $now >= $challenge->expiresAt
            || $challenge->keyAlgorithm !== $expectedKey->algorithm
            || ! hash_equals($challenge->keyFingerprint, $expectedKey->fingerprint)
            || ! $expectedKey->verifies($challenge->signingPayload(), $rawSignature)) {
            return false;
        }

        return $this->consumer->consumeIfActive($challenge, $now);
    }
}
