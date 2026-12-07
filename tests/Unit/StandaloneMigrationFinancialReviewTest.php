<?php

namespace Tests\Unit;

use App\Services\Subscriptions\StandaloneMigrationFinancialReview;
use App\Services\Subscriptions\StandaloneMigrationIdentityMap;
use PDO;
use PHPUnit\Framework\TestCase;

final class StandaloneMigrationFinancialReviewTest extends TestCase
{
    public function test_candidate_ids_are_stable_and_separated_by_scope(): void
    {
        $map = new StandaloneMigrationIdentityMap;
        $id = $map->candidate('tenant-a', 'sub-a', 'db-a', 'sales', 'row-a');
        self::assertMatchesRegularExpression('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $id);
        self::assertSame($id, $map->candidate('tenant-a', 'sub-a', 'db-a', 'sales', 'row-a'));
        self::assertNotSame($id, $map->candidate('tenant-b', 'sub-a', 'db-a', 'sales', 'row-a'));
        self::assertNotSame($id, $map->candidate('tenant-a', 'sub-a', 'db-b', 'sales', 'row-a'));
        self::assertNotSame($id, $map->candidate('tenant-a', 'sub-a', 'db-a', 'customers', 'row-a'));
    }

    public function test_exact_journals_cash_change_and_supplier_payments_reconcile(): void
    {
        $db = $this->fixture();
        $result = (new StandaloneMigrationFinancialReview)->inspect($db);
        self::assertTrue($result['source_financial_checks_pass']);
        self::assertSame([], $result['issues']);
        self::assertSame(['journal_entries' => 1, 'completed_sales' => 1, 'purchase_invoices' => 1], $result['checked']);
        self::assertFalse($result['target_financial_reconciliation_verified']);
    }

    public function test_source_inconsistencies_are_reported_without_adjustment(): void
    {
        $db = $this->fixture();
        $db->exec("DELETE FROM stage_rows WHERE table_name IN ('journal_lines', 'supplier_payments')");
        $this->row($db, 'journal_lines', ['journal_entry_id' => 'j1', 'debit' => '0.3001', 'credit' => '0']);
        $result = (new StandaloneMigrationFinancialReview)->inspect($db);
        self::assertFalse($result['source_financial_checks_pass']);
        self::assertSame(1, $result['issues']['journal_line_total_mismatch']);
        self::assertSame(1, $result['issues']['supplier_payment_total_mismatch']);
    }

    private function fixture(): PDO
    {
        $db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE stage_rows (table_name TEXT, payload TEXT)');
        $this->row($db, 'journal_entries', ['id' => 'j1', 'total_debit' => '0.3000', 'total_credit' => '0.3000']);
        $this->row($db, 'journal_lines', ['journal_entry_id' => 'j1', 'debit' => '0.1000', 'credit' => '0']);
        $this->row($db, 'journal_lines', ['journal_entry_id' => 'j1', 'debit' => '0.2000', 'credit' => '0']);
        $this->row($db, 'journal_lines', ['journal_entry_id' => 'j1', 'debit' => '0', 'credit' => '0.3000']);
        $this->row($db, 'sales', ['id' => 's1', 'status' => 'completed', 'currency' => 'AFN',
            'subtotal' => '12', 'discount_total' => '2', 'tax_total' => '0',
            'grand_total' => '10', 'paid_total' => '10', 'due_total' => '0', 'change_total' => '2']);
        $this->row($db, 'sale_lines', ['sale_id' => 's1', 'line_total' => '10']);
        $this->row($db, 'sale_payments', ['sale_id' => 's1', 'currency' => 'AFN', 'method' => 'cash', 'amount' => '12']);
        $this->row($db, 'purchase_invoices', ['id' => 'p1', 'supplier_id' => 'supplier-a', 'currency' => 'AFN',
            'grand_total' => '100', 'paid_total' => '30', 'balance_due' => '70']);
        $this->row($db, 'supplier_payments', ['purchase_invoice_id' => 'p1', 'supplier_id' => 'supplier-a',
            'currency' => 'AFN', 'amount' => '30']);

        return $db;
    }

    private function row(PDO $db, string $table, array $fields): void
    {
        $payload = json_encode(array_map(static fn (string $value): array => ['text', $value], $fields), JSON_THROW_ON_ERROR);
        $db->prepare('INSERT INTO stage_rows VALUES (?, ?)')->execute([$table, $payload]);
    }
}
