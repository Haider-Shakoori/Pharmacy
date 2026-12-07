<?php

namespace Tests\Unit;

use App\Services\Subscriptions\EditionMigrationReconciliation;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EditionMigrationReconciliationTest extends TestCase
{
    public function test_reordered_records_are_equivalent_and_manifest_is_deterministic(): void
    {
        $a = $this->row('a', 'value-a');
        $b = $this->row('b', 'value-b');
        $result = (new EditionMigrationReconciliation)->compare(
            ['sales' => [$a, $b], 'medicines' => []],
            ['medicines' => [], 'sales' => [$b, $a]],
            ['sales', 'medicines'],
        );
        self::assertTrue($result['fingerprints_match']);
        self::assertSame($result['source_manifest_digest'], $result['target_manifest_digest']);
        self::assertSame(2, $result['tables']['sales']['source_count']);
    }

    public function test_missing_extra_and_conflicting_records_are_distinct(): void
    {
        $result = (new EditionMigrationReconciliation)->compare(
            ['sales' => [$this->row('a', 'old'), $this->row('b', 'unchanged')]],
            ['sales' => [$this->row('a', 'new'), $this->row('c', 'extra')]],
            ['sales'],
        );
        self::assertFalse($result['fingerprints_match']);
        self::assertNotSame($result['source_manifest_digest'], $result['target_manifest_digest']);
        self::assertSame([
            'source_count' => 2, 'target_count' => 2, 'missing' => 1, 'extra' => 1, 'conflicts' => 1,
        ], $result['tables']['sales']);
    }

    public function test_missing_table_is_not_treated_as_empty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EditionMigrationReconciliation)->compare(['sales' => []], [], ['sales']);
    }

    public function test_duplicate_identity_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EditionMigrationReconciliation)->compare(
            ['sales' => [$this->row('a', 'old'), $this->row('a', 'new')]],
            ['sales' => []],
            ['sales'],
        );
    }

    private function row(string $identity, string $value): array
    {
        return ['identity' => hash('sha256', $identity), 'content' => hash('sha256', $value)];
    }
}
