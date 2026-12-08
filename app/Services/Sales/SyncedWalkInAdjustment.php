<?php

namespace App\Services\Sales;

use App\Models\Sale;
use App\Models\SaleLine;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/**
 * Versioned offline sale contract. The ordered lines contain the original
 * server-verifiable net amounts and the exact adjusted net amounts.
 * Never use a client-reported adjusted unit price as an allocation weight.
 */
final class SyncedWalkInAdjustment
{
    public const AUDIT_PREFIX = 'Offline walk-in adjustment v1: ';

    public static function fingerprint(array $data): string
    {
        $adjustment = $data['walk_in_adjustment_v1'];

        return hash('sha256', json_encode([
            'location' => $data['stock_location_id'],
            'customer' => $data['customer_id'] ?? null,
            'original' => self::amount($adjustment['original_total']),
            'target' => self::amount($adjustment['target_total']),
            'lines' => array_map(static fn (array $line): array => [
                'medicine' => $line['medicine_id'],
                'quantity' => self::amount($line['quantity']),
                'discount' => self::amount($line['discount_amount'] ?? '0'),
                'original' => self::amount($line['original_line_total']),
                'adjusted' => self::amount($line['adjusted_line_total']),
            ], $data['lines']),
            'payments' => array_map(static fn (array $payment): array => [
                'method' => $payment['method'],
                'amount' => self::amount($payment['amount']),
                'reference' => $payment['reference'] ?? null,
            ], $data['payments']),
            'prescription' => $data['prescription_reference'] ?? null,
            'prescriber' => $data['prescriber_name'] ?? null,
            'prescription_date' => $data['prescription_date'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    /** @param list<SaleLine> $lines */
    public static function apply(Sale $sale, array $lines, array $data): BigDecimal
    {
        $adjustment = $data['walk_in_adjustment_v1'];
        $original = BigDecimal::of(self::amount($adjustment['original_total']));
        $target = BigDecimal::of(self::amount($adjustment['target_total']));
        $base = BigDecimal::zero();
        $weights = [];

        foreach ($lines as $index => $line) {
            $weight = BigDecimal::of((string) $line->line_total);
            if ($weight->compareTo(self::amount($data['lines'][$index]['original_line_total'])) !== 0) {
                self::reject('Original line amount changed; reconcile the offline sale before retrying.');
            }
            $base = $base->plus($weight);
            $weights[$index] = (string) $weight;
        }

        if (! $base->isPositive() || $base->compareTo($original) !== 0 || $target->isLessThan($base)) {
            self::reject('Original or adjusted invoice total does not match the authoritative sale.');
        }

        $cash = BigDecimal::zero();
        foreach ($data['payments'] as $payment) {
            if ($payment['method'] !== 'cash') {
                self::reject('Only cash payments qualify for an offline walk-in adjustment.');
            }
            $cash = $cash->plus(self::amount($payment['amount']));
        }
        if ($cash->compareTo($target) !== 0) {
            self::reject('Adjusted invoice total must equal the cash received.');
        }

        $shares = WalkInTotalAllocator::distribute($weights, (string) $target->minus($base));
        foreach ($lines as $index => $line) {
            $net = BigDecimal::of($weights[$index])->plus($shares[$index]);
            if ($net->compareTo(self::amount($data['lines'][$index]['adjusted_line_total'])) !== 0) {
                self::reject('Adjusted line amount does not match the authoritative proportional allocation.');
            }
            $gross = $net->plus($line->discount_amount);
            $allocations = $line->allocations()->orderBy('id')->get();
            $allocationWeights = $allocations->pluck('line_total', 'id')->all();
            if (! BigDecimal::of((string) $line->quantity)->isPositive()) {
                self::reject('Adjusted line requires a positive quantity.');
            }
            if ($gross->isPositive() && ! collect($allocationWeights)->contains(
                static fn ($amount): bool => BigDecimal::of((string) $amount)->isPositive()
            )) {
                self::reject('Adjusted line requires a positive original batch amount.');
            }
            $totals = WalkInTotalAllocator::distribute($allocationWeights, (string) $gross);
            foreach ($allocations as $allocation) {
                $amount = BigDecimal::of($totals[$allocation->id]);
                $allocation->update([
                    'line_total' => (string) $amount,
                    'unit_price' => self::unitPrice($amount, $allocation->quantity),
                ]);
            }
            $line->update([
                'line_total' => (string) $net,
                'unit_price' => self::unitPrice($gross, $line->quantity),
            ]);
        }

        $sale->update([
            'notes' => self::AUDIT_PREFIX.$original.' -> '.$target.' AFN; hash='.self::fingerprint($data),
        ]);

        return $target;
    }

    private static function amount(mixed $value): string
    {
        return (string) BigDecimal::of((string) $value)->toScale(4);
    }

    private static function unitPrice(BigDecimal $amount, mixed $quantity): string
    {
        $price = $amount->dividedBy((string) $quantity, 4, RoundingMode::HalfUp);
        if ($price->isGreaterThan('999999999999')) {
            self::reject('Adjusted unit price exceeds the supported limit.');
        }

        return (string) $price;
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages(['walk_in_adjustment_v1' => $message]);
    }
}
