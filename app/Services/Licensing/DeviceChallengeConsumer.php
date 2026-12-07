<?php

namespace App\Services\Licensing;

interface DeviceChallengeConsumer
{
    /**
     * Atomically compare the complete trusted stored challenge, unused state and
     * strict expiry, and mark it as consumed. Return true for exactly one
     * successful state change; never return true for a stale or absent record.
     *
     * For entitlement issuance or registration, perform the compare-and-consume
     * in the same server transaction as the protected state change. The
     * caller must fail the operation if this method returns false or throws.
     */
    public function consumeIfActive(DeviceKeyChallenge $challenge, int $now): bool;
}
