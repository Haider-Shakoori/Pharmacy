<?php

namespace App\Services\Subscriptions;

use InvalidArgumentException;

/**
 * Deterministic candidate cloud identifiers, never proof of a free target ID.
 * Preserve source IDs separately; target collision checks and mappings of
 * existing users/system accounts are mandatory before any real import.
 */
final class StandaloneMigrationIdentityMap
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public function candidate(string $tenantId, string $subscriptionId, string $databaseId, string $table, string $sourceId): string
    {
        if ($tenantId === '' || $subscriptionId === '' || $databaseId === ''
            || ! in_array($table, StandaloneMigrationStagingImport::TABLES, true)
            || $sourceId === '' || strlen($sourceId) > 64) {
            throw new InvalidArgumentException('Invalid migration identity scope.');
        }
        $bytes = substr(hash('sha256', json_encode([
            'darmaltoon.migration-id.v1', $tenantId, $subscriptionId, $databaseId, $table, $sourceId,
        ], JSON_THROW_ON_ERROR), true), 0, 16);
        // A ULID-shaped 128-bit identifier with two leading zero bits.
        // The timestamp portion is not a meaningful creation date.
        $bits = '00';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $result = '';
        foreach (str_split($bits, 5) as $part) {
            $result .= self::ALPHABET[bindec($part)];
        }

        return $result;
    }
}
