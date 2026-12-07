<?php

namespace App\Services\Subscriptions;

use InvalidArgumentException;
use PDO;

/**
 * Source-format rehearsal only. No Laravel database connection, tenant write,
 * network call or operational publication is involved. The trusted caller must
 * acquire consent and verify the exact artifact independently before invoking.
 */
final class StandaloneMigrationStagingImport
{
    public const TABLES = [
        'batch_status_events', 'branches', 'cashier_shifts', 'customers',
        'daily_closing_events', 'daily_closings', 'expense_categories', 'expenses',
        'goods_receipt_lines', 'goods_receipts', 'inventory_adjustment_lines', 'inventory_adjustments',
        'journal_entries', 'journal_lines', 'ledger_accounts', 'manufacturers',
        'medicine_categories', 'medicines', 'product_batches', 'purchase_invoices',
        'purchase_order_lines', 'purchase_orders', 'sale_batch_allocations', 'sale_lines',
        'sale_payments', 'sale_return_allocations', 'sale_return_lines', 'sale_return_refunds',
        'sale_returns', 'sales', 'stock_locations', 'stock_movements', 'supplier_payments', 'suppliers',
    ];

    private const MAX_BYTES = 32 * 1024 * 1024;

    private const MAX_ROWS = 100_000;

    // Confirmed source relationships. The remaining schema and cloud mappings
    // need their own reviewed migration adapters.
    private const RELATIONS = [
        'stock_locations' => ['branch_id' => ['branches', false]],
        'product_batches' => ['medicine_id' => ['medicines', false], 'branch_id' => ['branches', false],
            'stock_location_id' => ['stock_locations', false], 'supplier_id' => ['suppliers', true]],
        'sales' => ['stock_location_id' => ['stock_locations', false], 'customer_id' => ['customers', true]],
        'sale_lines' => ['sale_id' => ['sales', false], 'medicine_id' => ['medicines', false]],
        'sale_payments' => ['sale_id' => ['sales', false]],
        'journal_lines' => ['journal_entry_id' => ['journal_entries', false],
            'ledger_account_id' => ['ledger_accounts', false], 'stock_location_id' => ['stock_locations', true]],
        'ledger_accounts' => ['parent_id' => ['ledger_accounts', true]],
        'medicines' => ['medicine_category_id' => ['medicine_categories', true], 'manufacturer_id' => ['manufacturers', true]],
        'purchase_orders' => ['supplier_id' => ['suppliers', false]],
        'purchase_order_lines' => ['purchase_order_id' => ['purchase_orders', false], 'medicine_id' => ['medicines', false]],
        'goods_receipts' => ['purchase_order_id' => ['purchase_orders', false], 'supplier_id' => ['suppliers', false], 'stock_location_id' => ['stock_locations', true]],
        'goods_receipt_lines' => ['goods_receipt_id' => ['goods_receipts', false], 'purchase_order_line_id' => ['purchase_order_lines', false], 'medicine_id' => ['medicines', false]],
        'purchase_invoices' => ['supplier_id' => ['suppliers', false], 'purchase_order_id' => ['purchase_orders', true], 'goods_receipt_id' => ['goods_receipts', true]],
        'supplier_payments' => ['purchase_invoice_id' => ['purchase_invoices', false], 'supplier_id' => ['suppliers', false]],
        'stock_movements' => ['product_batch_id' => ['product_batches', false], 'medicine_id' => ['medicines', false],
            'branch_id' => ['branches', false], 'stock_location_id' => ['stock_locations', false]],
        'batch_status_events' => ['product_batch_id' => ['product_batches', false]],
        'inventory_adjustments' => ['stock_location_id' => ['stock_locations', false]],
        'inventory_adjustment_lines' => ['inventory_adjustment_id' => ['inventory_adjustments', false], 'product_batch_id' => ['product_batches', false]],
        'sale_batch_allocations' => ['sale_line_id' => ['sale_lines', false], 'product_batch_id' => ['product_batches', false], 'stock_movement_id' => ['stock_movements', false]],
        'sale_returns' => ['sale_id' => ['sales', false], 'stock_location_id' => ['stock_locations', false]],
        'sale_return_lines' => ['sale_return_id' => ['sale_returns', false], 'sale_line_id' => ['sale_lines', false], 'medicine_id' => ['medicines', false]],
        'sale_return_allocations' => ['sale_return_line_id' => ['sale_return_lines', false], 'sale_batch_allocation_id' => ['sale_batch_allocations', false],
            'product_batch_id' => ['product_batches', false], 'stock_movement_id' => ['stock_movements', true]],
        'sale_return_refunds' => ['sale_return_id' => ['sale_returns', false]],
    ];

    /**
     * Import into a disposable, private SQLite staging store and reconcile the
     * stored rows. All input values remain source-format; no customer data
     * should be returned or logged by the caller.
     */
    public function rehearse(string $artifact, string $expectedSha256, string $tenantId,
        string $subscriptionId, int $revision, string $databaseId, string $backupSha256): array
    {
        if (strlen($artifact) > self::MAX_BYTES || ! $this->digest($expectedSha256)
            || ! hash_equals($expectedSha256, hash('sha256', $artifact))) {
            throw new InvalidArgumentException('Migration artifact checksum or size is invalid.');
        }
        try {
            $input = json_decode($artifact, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('Migration artifact is not valid JSON.');
        }
        if (! is_array($input) || ($input['schema'] ?? null) !== 'darmaltoon.standalone-source.v1'
            || $tenantId === '' || $subscriptionId === '' || $revision < 1
            || ($input['tenant_id'] ?? null) !== $tenantId || ($input['subscription_id'] ?? null) !== $subscriptionId
            || ($input['revision'] ?? null) !== $revision || ($input['database_id'] ?? null) !== $databaseId
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $databaseId) !== 1
            || ! $this->digest($backupSha256) || ($input['backup_sha256'] ?? null) !== $backupSha256
            || ! is_string($input['source_migration'] ?? null) || $input['source_migration'] === ''
            || ! is_array($input['tables'] ?? null)) {
            throw new InvalidArgumentException('Migration source scope does not match the approved input.');
        }
        $tables = array_keys($input['tables']);
        sort($tables, SORT_STRING);
        $expected = self::TABLES;
        sort($expected, SORT_STRING);
        if ($tables !== $expected) {
            throw new InvalidArgumentException('The exact source table scope must be present.');
        }

        $db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE stage_rows (table_name TEXT NOT NULL, identity TEXT NOT NULL, content TEXT NOT NULL, payload TEXT NOT NULL, PRIMARY KEY (table_name, identity))');
        $insert = $db->prepare('INSERT INTO stage_rows VALUES (?, ?, ?, ?)');
        $db->exec('CREATE TABLE candidate_ids (table_name TEXT NOT NULL, source_identity TEXT NOT NULL, candidate_id TEXT NOT NULL UNIQUE, PRIMARY KEY (table_name, source_identity))');
        $mapInsert = $db->prepare('INSERT INTO candidate_ids VALUES (?, ?, ?)');
        $mapper = new StandaloneMigrationIdentityMap;
        $unmapped = [];
        $exists = $db->prepare('SELECT 1 FROM stage_rows WHERE table_name = ? AND identity = ?');
        $source = $target = [];
        $rowCount = 0;
        $db->beginTransaction();
        foreach ($expected as $table) {
            $source[$table] = $target[$table] = [];
            $rows = $input['tables'][$table];
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new InvalidArgumentException('Source table rows must be a list.');
            }
            $seen = [];
            foreach ($rows as $row) {
                if (++$rowCount > self::MAX_ROWS || ! is_array($row) || count($row) !== 3
                    || ! $this->digest($row['identity'] ?? null) || ! $this->digest($row['content'] ?? null)
                    || ! is_string($row['payload'] ?? null) || isset($seen[$row['identity']])
                    || ! hash_equals($row['content'], hash('sha256', $row['payload']))) {
                    throw new InvalidArgumentException('Invalid, repeated or modified source row.');
                }
                $fields = $this->fields($row['payload']);
                if (($fields['id'][0] ?? null) !== 'text' || trim($fields['id'][1]) === ''
                    || strlen($fields['id'][1]) > 64 || ! hash_equals($row['identity'], hash('sha256', $fields['id'][1]))) {
                    throw new InvalidArgumentException('Source row identity does not match its payload.');
                }
                $seen[$row['identity']] = true;
                $insert->execute([$table, $row['identity'], $row['content'], $row['payload']]);
                if ($table === 'expense_categories') {
                    $unmapped[$table] = ($unmapped[$table] ?? 0) + 1;
                } else {
                    $mapInsert->execute([$table, $row['identity'], $mapper->candidate(
                        $tenantId, $subscriptionId, $databaseId, $table, $fields['id'][1],
                    )]);
                }
                $source[$table][] = ['identity' => $row['identity'], 'content' => $row['content']];
            }
        }
        $db->commit();

        $conflicts = [];
        $stored = $db->query('SELECT table_name, identity, content, payload FROM stage_rows ORDER BY table_name, identity');
        while (($row = $stored->fetch(PDO::FETCH_ASSOC)) !== false) {
            $table = $row['table_name'];
            $target[$table][] = ['identity' => $row['identity'], 'content' => hash('sha256', $row['payload'])];
            $fields = $this->fields($row['payload']);
            foreach (self::RELATIONS[$table] ?? [] as $field => [$referenceTable, $nullable]) {
                $reference = $fields[$field] ?? null;
                $valid = is_array($reference) && ($reference[0] === 'text' || ($nullable && $reference[0] === 'null'));
                if ($valid && $reference[0] === 'text') {
                    $exists->execute([$referenceTable, hash('sha256', $reference[1])]);
                    $valid = $exists->fetchColumn() !== false;
                    $exists->closeCursor();
                }
                if (! $valid) {
                    $key = $table.'.'.$field;
                    $conflicts[$key] = ($conflicts[$key] ?? 0) + 1;
                }
            }
        }
        $reconciliation = (new EditionMigrationReconciliation)->compare($source, $target, $expected);
        $financial = (new StandaloneMigrationFinancialReview)->inspect($db);
        $inventory = (new StandaloneMigrationInventoryReview)->inspect($db);
        $mappedCount = (int) $db->query('SELECT COUNT(*) FROM candidate_ids')->fetchColumn();

        return [
            'artifact_sha256' => $expectedSha256,
            'source_migration' => $input['source_migration'],
            'records' => $rowCount,
            'reconciliation' => $reconciliation,
            'source_relationship_conflicts' => $conflicts,
            'source_stage_matches' => $reconciliation['fingerprints_match'] && $conflicts === [],
            'identity_mapping' => [
                'candidate_ids' => $mappedCount,
                'unmapped_source_tables' => $unmapped,
                'target_collisions_checked' => false,
                'user_and_system_account_mapping_verified' => false,
            ],
            'financial_review' => $financial,
            'inventory_return_review' => $inventory,
            'cloud_mapping_verified' => false,
            'transfer_authorized' => false,
        ];
    }

    private function fields(string $payload): array
    {
        try {
            $fields = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('Invalid source row payload.');
        }
        if (! is_array($fields) || ! isset($fields['id']) || count($fields) > 256) {
            throw new InvalidArgumentException('Invalid source row fields.');
        }
        foreach ($fields as $name => $field) {
            if (! is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1
                || preg_match('/password|secret|token|credential/i', $name) === 1
                || ! is_array($field) || ! array_is_list($field) || count($field) !== 2) {
                throw new InvalidArgumentException('Unsupported source field.');
            }
            [$type, $value] = $field;
            $valid = match ($type) {
                'null' => $value === null,
                'text' => is_string($value),
                'integer' => is_string($value) && preg_match('/\A(?:0|-?[1-9][0-9]{0,18})\z/', $value) === 1,
                'real' => is_string($value) && is_numeric($value) && is_finite((float) $value),
                default => false,
            };
            if (! $valid) {
                throw new InvalidArgumentException('Invalid source field storage type.');
            }
        }

        return $fields;
    }

    private function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }
}
