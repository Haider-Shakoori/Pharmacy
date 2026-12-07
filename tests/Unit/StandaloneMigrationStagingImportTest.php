<?php

namespace Tests\Unit;

use App\Services\Subscriptions\StandaloneMigrationStagingImport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class StandaloneMigrationStagingImportTest extends TestCase
{
    private const DATABASE = '11111111-1111-4111-8111-111111111111';

    public function test_source_rows_are_staged_and_reconciled_without_operational_authority(): void
    {
        $input = $this->artifact();
        $input['tables']['branches'][] = $this->row('branch-1');
        $input['tables']['stock_locations'][] = $this->row('location-1', ['branch_id' => ['text', 'branch-1']]);
        $result = $this->rehearse($input);
        self::assertSame(2, $result['records']);
        self::assertTrue($result['source_stage_matches']);
        self::assertTrue($result['reconciliation']['fingerprints_match']);
        self::assertFalse($result['cloud_mapping_verified']);
        self::assertFalse($result['transfer_authorized']);
    }

    public function test_orphan_reference_is_reported_not_silently_repaired(): void
    {
        $input = $this->artifact();
        $input['tables']['stock_locations'][] = $this->row('location-1', ['branch_id' => ['text', 'missing-branch']]);
        $result = $this->rehearse($input);
        self::assertFalse($result['source_stage_matches']);
        self::assertSame(['stock_locations.branch_id' => 1], $result['source_relationship_conflicts']);
    }

    public function test_other_tenant_artifact_is_rejected(): void
    {
        $input = $this->artifact();
        $input['tenant_id'] = 'other-tenant';
        $this->expectException(InvalidArgumentException::class);
        $this->rehearse($input);
    }

    public function test_missing_table_is_rejected(): void
    {
        $input = $this->artifact();
        unset($input['tables']['journal_lines']);
        $this->expectException(InvalidArgumentException::class);
        $this->rehearse($input);
    }

    public function test_modified_row_and_duplicate_identity_are_rejected(): void
    {
        $input = $this->artifact();
        $row = $this->row('branch-1');
        $input['tables']['branches'] = [$row, $row];
        $this->expectException(InvalidArgumentException::class);
        $this->rehearse($input);
    }

    public function test_changed_payload_is_rejected_even_with_new_artifact_checksum(): void
    {
        $input = $this->artifact();
        $row = $this->row('branch-1');
        $row['payload'] = $this->row('branch-2')['payload'];
        $input['tables']['branches'][] = $row;
        $this->expectException(InvalidArgumentException::class);
        $this->rehearse($input);
    }

    private function artifact(): array
    {
        return [
            'schema' => 'darmaltoon.standalone-source.v1',
            'tenant_id' => 'tenant-a', 'subscription_id' => 'subscription-a',
            'revision' => 1, 'database_id' => self::DATABASE,
            'backup_sha256' => str_repeat('a', 64), 'source_migration' => 'fixture-migration',
            'tables' => array_fill_keys(StandaloneMigrationStagingImport::TABLES, []),
        ];
    }

    private function row(string $id, array $fields = []): array
    {
        $payload = json_encode(['id' => ['text', $id], ...$fields], JSON_THROW_ON_ERROR);

        return ['identity' => hash('sha256', $id), 'content' => hash('sha256', $payload), 'payload' => $payload];
    }

    private function rehearse(array $input): array
    {
        $artifact = json_encode($input, JSON_THROW_ON_ERROR);

        return (new StandaloneMigrationStagingImport)->rehearse($artifact, hash('sha256', $artifact),
            'tenant-a', 'subscription-a', 1, self::DATABASE, str_repeat('a', 64));
    }
}
