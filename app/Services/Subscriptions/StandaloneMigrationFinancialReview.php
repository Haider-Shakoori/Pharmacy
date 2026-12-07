<?php

namespace App\Services\Subscriptions;

use Brick\Math\BigDecimal;
use InvalidArgumentException;
use PDO;

/** Source accounting checks only; never a financial posting or a cloud balance assertion. */
final class StandaloneMigrationFinancialReview
{
    public function inspect(PDO $stage): array
    {
        $issues = [];
        $journal = $sales = $purchases = [];
        $checked = ['journal_entries' => 0, 'completed_sales' => 0, 'purchase_invoices' => 0];

        foreach ($this->rows($stage, 'journal_entries') as $row) {
            $checked['journal_entries']++;
            try {
                $debit = $this->money($row, 'total_debit');
                $credit = $this->money($row, 'total_credit');
                $journal[$this->text($row, 'id')] = [
                    'expected_debit' => $debit, 'expected_credit' => $credit,
                    'debit' => BigDecimal::zero(), 'credit' => BigDecimal::zero(), 'count' => 0,
                ];
                if ($debit->isNegative() || $credit->isNegative() || ! $debit->isEqualTo($credit)) {
                    $this->issue($issues, 'journal_header_unbalanced');
                }
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'journal_header_invalid');
            }
        }
        foreach ($this->rows($stage, 'journal_lines') as $row) {
            try {
                $id = $this->text($row, 'journal_entry_id');
                $debit = $this->money($row, 'debit');
                $credit = $this->money($row, 'credit');
                if (! isset($journal[$id])) {
                    $this->issue($issues, 'journal_line_orphan');

                    continue;
                }
                if ($debit->isNegative() || $credit->isNegative() || $debit->isZero() === $credit->isZero()) {
                    $this->issue($issues, 'journal_line_invalid_side');
                }
                $journal[$id]['debit'] = $journal[$id]['debit']->plus($debit);
                $journal[$id]['credit'] = $journal[$id]['credit']->plus($credit);
                $journal[$id]['count']++;
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'journal_line_invalid');
            }
        }
        foreach ($journal as $totals) {
            if ($totals['count'] === 0 || ! $totals['debit']->isEqualTo($totals['credit'])
                || ! $totals['debit']->isEqualTo($totals['expected_debit'])
                || ! $totals['credit']->isEqualTo($totals['expected_credit'])) {
                $this->issue($issues, 'journal_line_total_mismatch');
            }
        }

        foreach ($this->rows($stage, 'sales') as $row) {
            try {
                if ($this->text($row, 'status') !== 'completed') {
                    continue;
                }
                $checked['completed_sales']++;
                $grand = $this->money($row, 'grand_total');
                $paid = $this->money($row, 'paid_total');
                $due = $this->money($row, 'due_total');
                $change = $this->money($row, 'change_total');
                $subtotal = $this->money($row, 'subtotal');
                $discount = $this->money($row, 'discount_total');
                $tax = $this->money($row, 'tax_total');
                if (! $subtotal->minus($discount)->plus($tax)->isEqualTo($grand)
                    || ! $paid->plus($due)->isEqualTo($grand)
                    || $grand->isNegative() || $paid->isNegative() || $due->isNegative() || $change->isNegative()) {
                    $this->issue($issues, 'sale_header_total_mismatch');
                }
                $sales[$this->text($row, 'id')] = [
                    'currency' => $this->text($row, 'currency'), 'grand' => $grand,
                    'paid' => $paid->plus($change), 'due' => $due,
                    'received' => BigDecimal::zero(), 'credit' => BigDecimal::zero(),
                    'lines' => BigDecimal::zero(), 'line_count' => 0,
                ];
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'sale_header_invalid');
            }
        }
        foreach ($this->rows($stage, 'sale_lines') as $row) {
            try {
                $id = $this->text($row, 'sale_id');
                if (isset($sales[$id])) {
                    $sales[$id]['lines'] = $sales[$id]['lines']->plus($this->money($row, 'line_total'));
                    $sales[$id]['line_count']++;
                }
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'sale_line_invalid');
            }
        }
        foreach ($this->rows($stage, 'sale_payments') as $row) {
            try {
                $id = $this->text($row, 'sale_id');
                if (! isset($sales[$id])) {
                    continue;
                }
                $amount = $this->money($row, 'amount');
                if ($amount->isNegative() || $amount->isZero() || $this->text($row, 'currency') !== $sales[$id]['currency']) {
                    $this->issue($issues, 'sale_payment_invalid');
                }
                $key = $this->text($row, 'method') === 'credit' ? 'credit' : 'received';
                $sales[$id][$key] = $sales[$id][$key]->plus($amount);
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'sale_payment_invalid');
            }
        }
        foreach ($sales as $totals) {
            if ($totals['line_count'] === 0 || ! $totals['lines']->isEqualTo($totals['grand'])) {
                $this->issue($issues, 'sale_line_total_mismatch');
            }
            if (! $totals['received']->isEqualTo($totals['paid']) || ! $totals['credit']->isEqualTo($totals['due'])) {
                $this->issue($issues, 'sale_payment_total_mismatch');
            }
        }

        foreach ($this->rows($stage, 'purchase_invoices') as $row) {
            $checked['purchase_invoices']++;
            try {
                $grand = $this->money($row, 'grand_total');
                $paid = $this->money($row, 'paid_total');
                $due = $this->money($row, 'balance_due');
                if ($grand->isNegative() || $paid->isNegative() || $due->isNegative() || ! $paid->plus($due)->isEqualTo($grand)) {
                    $this->issue($issues, 'purchase_invoice_total_mismatch');
                }
                $purchases[$this->text($row, 'id')] = [
                    'supplier' => $this->text($row, 'supplier_id'), 'currency' => $this->text($row, 'currency'),
                    'paid' => $paid, 'payments' => BigDecimal::zero(),
                ];
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'purchase_invoice_invalid');
            }
        }
        foreach ($this->rows($stage, 'supplier_payments') as $row) {
            try {
                $id = $this->text($row, 'purchase_invoice_id');
                if (! isset($purchases[$id])) {
                    $this->issue($issues, 'supplier_payment_orphan');

                    continue;
                }
                $amount = $this->money($row, 'amount');
                if ($amount->isNegative() || $amount->isZero()
                    || $this->text($row, 'supplier_id') !== $purchases[$id]['supplier']
                    || $this->text($row, 'currency') !== $purchases[$id]['currency']) {
                    $this->issue($issues, 'supplier_payment_invalid');
                }
                $purchases[$id]['payments'] = $purchases[$id]['payments']->plus($amount);
            } catch (InvalidArgumentException) {
                $this->issue($issues, 'supplier_payment_invalid');
            }
        }
        foreach ($purchases as $totals) {
            if (! $totals['payments']->isEqualTo($totals['paid'])) {
                $this->issue($issues, 'supplier_payment_total_mismatch');
            }
        }
        ksort($issues);

        return ['checked' => $checked, 'issues' => $issues, 'source_financial_checks_pass' => $issues === [],
            'target_financial_reconciliation_verified' => false];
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
        $value = $row[$key] ?? null;
        if (($value[0] ?? null) !== 'text' || ! is_string($value[1] ?? null) || $value[1] === '') {
            throw new InvalidArgumentException('Missing source text field.');
        }

        return $value[1];
    }

    private function money(array $row, string $key): BigDecimal
    {
        $field = $row[$key] ?? null;
        $value = $field[1] ?? null;
        // SQLite REAL is deliberately not accepted for exact monetary evidence.
        if (! in_array($field[0] ?? null, ['text', 'integer'], true) || ! is_string($value)
            || preg_match('/\A-?[0-9]{1,16}(?:\.[0-9]{1,4})?\z/', $value) !== 1) {
            throw new InvalidArgumentException('Exact source monetary value is unavailable.');
        }

        return BigDecimal::of($value);
    }

    private function issue(array &$issues, string $code): void
    {
        $issues[$code] = ($issues[$code] ?? 0) + 1;
    }
}
