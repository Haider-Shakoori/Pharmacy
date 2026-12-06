<?php

namespace App\Services\Mobile;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use JsonException;

class MobileSyncCursor
{
    public function decode(?string $cursor, ?string $binding = null): array
    {
        if ($cursor === null || $cursor === '') {
            return [
                'updated_at' => CarbonImmutable::createFromTimestampUTC(0),
                'id' => '',
            ];
        }

        if ($binding !== null) {
            $parts = explode('.', $cursor);
            if (count($parts) !== 3 || $parts[0] !== 'bs1' || ! hash_equals($this->signature($binding, $parts[1]), $parts[2])) {
                throw $this->invalid();
            }
            $cursor = $parts[1];
        }

        $raw = $this->decodeBase64Url($cursor);

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->invalid();
        }

        if (! is_array($decoded) ||
            ! is_string($decoded['updated_at'] ?? null) ||
            ! is_string($decoded['id'] ?? null)) {
            throw $this->invalid();
        }

        try {
            $updatedAt = CarbonImmutable::parse($decoded['updated_at'])->utc();
        } catch (\Throwable) {
            throw $this->invalid();
        }

        return [
            'updated_at' => $updatedAt,
            'id' => $decoded['id'],
        ];
    }

    public function encode(object $model, ?string $binding = null): string
    {
        $payload = json_encode([
            'updated_at' => $model->updated_at->toISOString(),
            'id' => (string) $model->id,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');

        return $binding === null ? $encoded : 'bs1.'.$encoded.'.'.$this->signature($binding, $encoded);
    }

    public function decodeTransferSequence(?string $cursor, string $binding): int
    {
        if ($cursor === null || $cursor === '') {
            return 0;
        }
        $parts = explode('.', $cursor);
        if (count($parts) !== 3 || $parts[0] !== 'bt1'
            || ! preg_match('/^[1-9][0-9]{0,17}$/D', $parts[1])
            || ! hash_equals($this->signature('transfer-sequence:'.$binding, $parts[1]), $parts[2])) {
            throw $this->invalid();
        }

        return (int) $parts[1];
    }

    public function encodeTransferSequence(int $sequence, string $binding): string
    {
        return 'bt1.'.$sequence.'.'.$this->signature('transfer-sequence:'.$binding, (string) $sequence);
    }

    private function signature(string $binding, string $encoded): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new \RuntimeException('Branch cursor signing key is unavailable.');
        }

        return hash_hmac('sha256', 'darmaltoon-branch-cursor-v1:'.$binding.':'.$encoded, $key);
    }

    private function decodeBase64Url(string $value): string
    {
        $padding = strlen($value) % 4;
        if ($padding !== 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        if ($decoded === false) {
            throw $this->invalid();
        }

        return $decoded;
    }

    private function invalid(): ValidationException
    {
        return ValidationException::withMessages([
            'cursor' => 'The synchronization cursor is invalid.',
        ]);
    }
}
