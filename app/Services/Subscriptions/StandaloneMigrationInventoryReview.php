<?php

namespace App\Services\Subscriptions;

use Brick\Math\BigDecimal;
use InvalidArgumentException;
use PDO;

/** Checks source inventory quantities and completed returns without posting or repairing records. */
final class StandaloneMigrationInventoryReview
{
    public function inspect(PDO $stage): array
    {
        $issues = [];
        $batches = $returns = $lines = $sold = [];
        foreach ($this->rows($stage, 'product_batches') as $row) {
            try {
                $quantity = $this->number($row, 'available_quantity');
                $batches[$this->text($row, 'id')] = [
                    'quantity' => $quantity, 'delta' => BigDecimal::zero(),
                    'medicine' => $this->text($row, 'medicine_id'), 'branch' => $this->text($row, 'branch_id'),
                    'location' => $this->text($row, 'stock_location_id'),
                ];
                if ($quantity->isNegative()) {
                    $this->issue($issues, 'negative_batch_stock');
                }
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'invalid_batch');
            }
        }
        foreach ($this->rows($stage, 'stock_movements') as $row) {
            try {
                $id = $this->text($row, 'product_batch_id');
                if (! isset($batches[$id])) {
                    $this->issue($issues, 'orphan_stock_movement');

                    continue;
                }
                $delta = $this->number($row, 'quantity_delta');
                if ($this->text($row, 'medicine_id') !== $batches[$id]['medicine']
                    || $this->text($row, 'branch_id') !== $batches[$id]['branch']
                    || $this->text($row, 'stock_location_id') !== $batches[$id]['location']
                    || $this->number($row, 'balance_after')->isNegative()) {
                    $this->issue($issues, 'stock_movement_identity_or_balance');
                }
                $batches[$id]['delta'] = $batches[$id]['delta']->plus($delta);
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'invalid_stock_movement');
            }
        }
        foreach ($batches as $batch) {
            if (! $batch['quantity']->isEqualTo($batch['delta'])) {
                $this->issue($issues, 'batch_movement_total_mismatch');
            }
        }

        foreach ($this->rows($stage, 'sale_lines') as $row) {
            try {
                $sold[$this->text($row, 'id')] = [
                    'quantity' => $this->number($row, 'quantity'), 'returned' => BigDecimal::zero(),
                    'sale' => $this->text($row, 'sale_id'), 'medicine' => $this->text($row, 'medicine_id'),
                ];
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'invalid_original_sale_line');
            }
        }
        foreach ($this->rows($stage, 'sale_returns') as $row) {
            try {
                if ($this->text($row, 'status') !== 'completed') {
                    continue;
                }
                $returns[$this->text($row, 'id')] = [
                    'sale' => $this->text($row, 'sale_id'), 'refund' => $this->number($row, 'refund_total'),
                    'lines' => BigDecimal::zero(), 'payments' => BigDecimal::zero(),
                ];
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'invalid_return');
            }
        }
        foreach ($this->rows($stage, 'sale_return_lines') as $row) {
            try {
                $id = $this->text($row, 'sale_return_id');
                if (! isset($returns[$id])) {
                    continue;
                }
                $saleLine = $this->text($row, 'sale_line_id');
                $quantity = $this->number($row, 'quantity');
                $refund = $this->number($row, 'refund_amount');
                if (! isset($sold[$saleLine]) || $sold[$saleLine]['sale'] !== $returns[$id]['sale']
                    || $sold[$saleLine]['medicine'] !== $this->text($row, 'medicine_id')
                    || $quantity->isNegative() || $quantity->isZero() || $refund->isNegative()) {
                    $this->issue($issues, 'return_line_identity_or_amount');
                } else {
                    $sold[$saleLine]['returned'] = $sold[$saleLine]['returned']->plus($quantity);
                }
                $returns[$id]['lines'] = $returns[$id]['lines']->plus($refund);
                $lines[$this->text($row, 'id')] = ['quantity' => $quantity, 'allocated' => BigDecimal::zero()];
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'invalid_return_line');
            }
        }
        foreach ($this->rows($stage, 'sale_return_allocations') as $row) {
            try {
                $id = $this->text($row, 'sale_return_line_id');
                if (isset($lines[$id])) {
                    $quantity = $this->number($row, 'quantity');
                    if ($quantity->isNegative() || $quantity->isZero()) {
                        $this->issue($issues, 'invalid_return_allocation_quantity');
                    }
                    $lines[$id]['allocated'] = $lines[$id]['allocated']->plus($quantity);
                }
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'invalid_return_allocation');
            }
        }
        foreach ($this->rows($stage, 'sale_return_refunds') as $row) {
            try {
                $id = $this->text($row, 'sale_return_id');
                if (isset($returns[$id])) {
                    $amount = $this->number($row, 'amount');
                    if ($amount->isNegative() || $amount->isZero()) {
                        $this->issue($issues, 'invalid_refund_amount');
                    }
                    $returns[$id]['payments'] = $returns[$id]['payments']->plus($amount);
                }
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'invalid_refund');
            }
        }
        foreach ($sold as $sale) {
            if ($sale['returned']->isGreaterThan($sale['quantity'])) {
                $this->issue($issues, 'returned_quantity_exceeds_sale');
            }
        }
        foreach ($lines as $line) {
            if (! $line['quantity']->isEqualTo($line['allocated'])) {
                $this->issue($issues, 'return_allocation_quantity_mismatch');
            }
        }
        foreach ($returns as $return) {
            if ($return['refund']->isNegative() || $return['refund']->isZero()
                || ! $return['refund']->isEqualTo($return['lines'])
                || ! $return['refund']->isEqualTo($return['payments'])) {
                $this->issue($issues, 'return_refund_total_mismatch');
            }
        }
        ksort($issues);

        return [
            'checked_batches' => count($batches), 'checked_completed_returns' => count($returns),
            'issues' => $issues, 'source_inventory_return_checks_pass' => $issues === [],
            'target_inventory_verified' => false,
        ];
    }

    private function rows(PDO $stage, string $table): iterable
    {
        $query = $stage->prepare('SELECT payload FROM stage_rows WHERE table_name = ?');
        $query->execute([$table]);
        while (($payload = $query->fetchColumn()) !== false) {
            yield json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        }
    }

    private function text(array $row, string $key): string
    {
        if (($row[$key][0] ?? null) !== 'text' || ! is_string($row[$key][1] ?? null) || $row[$key][1] === '') {
            throw new InvalidArgumentException('Invalid source text.');
        }

        return $row[$key][1];
    }

    private function number(array $row, string $key): BigDecimal
    {
        $field = $row[$key] ?? null;
        if (! in_array($field[0] ?? null, ['text', 'integer'], true) || ! is_string($field[1] ?? null)
            || preg_match('/\A-?[0-9]{1,16}(?:\.[0-9]{1,4})?\z/', $field[1]) !== 1) {
            throw new InvalidArgumentException('Invalid exact source quantity or amount.');
        }

        return BigDecimal::of($field[1]);
    }

    private function issue(array &$issues, string $code): void
    {
        $issues[$code] = ($issues[$code] ?? 0) + 1;
    }
}
