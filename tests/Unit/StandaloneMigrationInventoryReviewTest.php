<?php

namespace Tests\Unit;

use App\Services\Subscriptions\StandaloneMigrationInventoryReview;
use PDO;
use PHPUnit\Framework\TestCase;

final class StandaloneMigrationInventoryReviewTest extends TestCase
{
    public function test_exact_stock_and_return_totals_are_reviewed(): void
    {
        $stage = $this->fixture();
        $result = (new StandaloneMigrationInventoryReview)->inspect($stage);
        self::assertTrue($result['source_inventory_return_checks_pass']);
        self::assertSame(1, $result['checked_batches']);
        self::assertSame(1, $result['checked_completed_returns']);
        self::assertFalse($result['target_inventory_verified']);
    }

    public function test_missing_movements_and_refunds_are_detected(): void
    {
        $stage = $this->fixture();
        $stage->exec("DELETE FROM stage_rows WHERE table_name IN ('stock_movements', 'sale_return_refunds')");
        $result = (new StandaloneMigrationInventoryReview)->inspect($stage);
        self::assertFalse($result['source_inventory_return_checks_pass']);
        self::assertSame(1, $result['issues']['batch_movement_total_mismatch']);
        self::assertSame(1, $result['issues']['return_refund_total_mismatch']);
    }

    private function fixture(): PDO
    {
        $stage = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $stage->exec('CREATE TABLE stage_rows (table_name TEXT, payload TEXT)');
        $rows = [
            ['product_batches', ['id' => 'b1', 'available_quantity' => '9', 'medicine_id' => 'm1', 'branch_id' => 'br1', 'stock_location_id' => 'loc1']],
            ['stock_movements', ['product_batch_id' => 'b1', 'quantity_delta' => '10', 'balance_after' => '10', 'medicine_id' => 'm1', 'branch_id' => 'br1', 'stock_location_id' => 'loc1']],
            ['stock_movements', ['product_batch_id' => 'b1', 'quantity_delta' => '-2', 'balance_after' => '8', 'medicine_id' => 'm1', 'branch_id' => 'br1', 'stock_location_id' => 'loc1']],
            ['stock_movements', ['product_batch_id' => 'b1', 'quantity_delta' => '1', 'balance_after' => '9', 'medicine_id' => 'm1', 'branch_id' => 'br1', 'stock_location_id' => 'loc1']],
            ['sale_lines', ['id' => 'l1', 'quantity' => '2', 'sale_id' => 's1', 'medicine_id' => 'm1']],
            ['sale_returns', ['id' => 'r1', 'status' => 'completed', 'sale_id' => 's1', 'refund_total' => '25.5000']],
            ['sale_return_lines', ['id' => 'rl1', 'sale_return_id' => 'r1', 'sale_line_id' => 'l1', 'medicine_id' => 'm1', 'quantity' => '1', 'refund_amount' => '25.5']],
            ['sale_return_allocations', ['sale_return_line_id' => 'rl1', 'quantity' => '1']],
            ['sale_return_refunds', ['sale_return_id' => 'r1', 'amount' => '25.5000']],
        ];
        $insert = $stage->prepare('INSERT INTO stage_rows VALUES (?, ?)');
        foreach ($rows as [$table, $fields]) {
            $insert->execute([$table, json_encode(array_map(static fn (string $value): array => ['text', $value], $fields), JSON_THROW_ON_ERROR)]);
        }

        return $stage;
    }
}
