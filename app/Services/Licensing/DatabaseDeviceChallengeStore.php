<?php

namespace App\Services\Licensing;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;

final readonly class DatabaseDeviceChallengeStore implements DeviceChallengeConsumer
{
    public const TABLE = 'license_device_challenges';

    public function __construct(private Connection $central, string $centralConnectionName)
    {
        if ($centralConnectionName === '' || $centralConnectionName === 'tenant' || $central->getName() !== $centralConnectionName) {
            throw new LogicException('Device challenges require the explicitly configured central connection.');
        }
    }

    /**
     * Record an already authorized server-issued challenge before exposing it.
     */
    public function recordIssued(DeviceKeyChallenge $challenge, int $now): void
    {
        if (! $this->isWithinLifetime($challenge, $now)) {
            throw new InvalidArgumentException('Only current server-issued device challenges can be recorded.');
        }

        $this->central->table(self::TABLE)->insert([
            'challenge_hash' => $this->idDigest($challenge),
            'context_hash' => $this->contextDigest($challenge),
            'issued_at' => $challenge->issuedAt,
            'expires_at' => $challenge->expiresAt,
            'consumed_at' => null,
        ]);
    }

    public function consumeIfActive(DeviceKeyChallenge $challenge, int $now): bool
    {
        if ($this->central->transactionLevel() < 1) {
            throw new LogicException('Consume must share the central transaction of the protected operation.');
        }
        if (! $this->isWithinLifetime($challenge, $now)) {
            return false;
        }

        return $this->central->table(self::TABLE)
            ->where('challenge_hash', $this->idDigest($challenge))
            ->where('context_hash', $this->contextDigest($challenge))
            ->where('issued_at', $challenge->issuedAt)
            ->where('expires_at', $challenge->expiresAt)
            ->where('expires_at', '>', $now)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => $now]) === 1;
    }

    /**
     * An opt-in maintenance task may remove a bounded batch after its lifetime.
     * No job is scheduled by this change.
     */
    public function pruneExpired(int $now, int $limit = 500): int
    {
        if ($now < 1 || $limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('A valid expiry-pruning time and bounded batch size are required.');
        }

        $expired = $this->central->table(self::TABLE)->where('expires_at', '<=', $now);
        $hashes = (clone $expired)->orderBy('expires_at')->orderBy('challenge_hash')
            ->limit($limit)->pluck('challenge_hash')->all();

        return $hashes === [] ? 0 : $expired->whereIn('challenge_hash', $hashes)->delete();
    }

    private function isWithinLifetime(DeviceKeyChallenge $challenge, int $now): bool
    {
        return $now >= $challenge->issuedAt && $now < $challenge->expiresAt;
    }

    private function idDigest(DeviceKeyChallenge $challenge): string
    {
        return hash('sha256', "darmaltoon.device-challenge.id.v1\0".$challenge->id);
    }

    private function contextDigest(DeviceKeyChallenge $challenge): string
    {
        return hash('sha256', "darmaltoon.device-challenge.context.v1\0".$challenge->signingPayload());
    }
}
