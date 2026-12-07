<?php

namespace App\Services\Subscriptions;

use InvalidArgumentException;

/**
 * Pure dry-run comparison of normalized record fingerprints, not an importer.
 * The caller must independently prove export completeness and tenant mapping.
 * Identifiers and contents must already be normalized to the same source identity.
 */
final class EditionMigrationReconciliation
{
    private const MAX_RECORDS = 100_000;

    /**
     * @param  array<string, list<array{identity: string, content: string}>>  $source
     * @param  array<string, list<array{identity: string, content: string}>>  $target
     * @param  list<string>  $expectedTables
     */
    public function compare(array $source, array $target, array $expectedTables): array
    {
        if ($expectedTables === [] || ! array_is_list($expectedTables)
            || count($expectedTables) !== count(array_unique($expectedTables))) {
            throw new InvalidArgumentException('A distinct, nonempty migration table scope is required.');
        }
        foreach ($expectedTables as $table) {
            if (! is_string($table) || preg_match('/\\A[a-z][a-z0-9_]{0,63}\\z/', $table) !== 1) {
                throw new InvalidArgumentException('Invalid migration table scope.');
            }
        }
        sort($expectedTables, SORT_STRING);
        $source = $this->normalize($source, $expectedTables);
        $target = $this->normalize($target, $expectedTables);

        $summary = [];
        $matches = true;
        foreach ($expectedTables as $table) {
            $before = $source[$table];
            $after = $target[$table];
            $missing = count(array_diff_key($before, $after));
            $extra = count(array_diff_key($after, $before));
            $conflicts = 0;
            foreach (array_intersect_key($before, $after) as $id => $hash) {
                if (! hash_equals($hash, $after[$id])) {
                    $conflicts++;
                }
            }
            $summary[$table] = [
                'source_count' => count($before),
                'target_count' => count($after),
                'missing' => $missing,
                'extra' => $extra,
                'conflicts' => $conflicts,
            ];
            $matches = $matches && $missing === 0 && $extra === 0 && $conflicts === 0;
        }

        return [
            'source_manifest_digest' => $this->manifestDigest($source),
            'target_manifest_digest' => $this->manifestDigest($target),
            'tables' => $summary,
            'fingerprints_match' => $matches,
        ];
    }

    private function normalize(array $records, array $expectedTables): array
    {
        $tables = array_keys($records);
        sort($tables, SORT_STRING);
        if ($tables !== $expectedTables) {
            throw new InvalidArgumentException('Every expected table must be present explicitly, even when empty.');
        }

        $normalized = [];
        $count = 0;
        foreach ($expectedTables as $table) {
            if (! is_array($records[$table]) || ! array_is_list($records[$table])) {
                throw new InvalidArgumentException('Invalid migration record list.');
            }
            $normalized[$table] = [];
            foreach ($records[$table] as $record) {
                if (++$count > self::MAX_RECORDS || ! is_array($record) || count($record) !== 2
                    || ! $this->isDigest($record['identity'] ?? null) || ! $this->isDigest($record['content'] ?? null)
                    || isset($normalized[$table][$record['identity']])) {
                    throw new InvalidArgumentException('Duplicate, invalid or excessive migration fingerprints.');
                }
                $normalized[$table][$record['identity']] = $record['content'];
            }
            ksort($normalized[$table], SORT_STRING);
        }

        return $normalized;
    }

    private function manifestDigest(array $normalized): string
    {
        return hash('sha256', json_encode([
            'schema' => 'darmaltoon.edition-migration-fingerprints.v1',
            'tables' => $normalized,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function isDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\\A[0-9a-f]{64}\\z/', $value) === 1;
    }
}
