<?php

namespace App\Services\Purchasing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

final class PurchaseReturnCostAllocation
{
    /**
     * Allocate the original purchase components across physical units, including bonus units.
     * Differences of cumulative rounded amounts keep repeated partial returns consistent.
     */
    public static function calculate(string $received, string $bonus, string $ordered, string $unitCost, string $discount, string $landed, string $alreadyReturned, string $quantity): array
    {
        $received = BigDecimal::of($received);
        $physical = $received->plus($bonus);
        $ordered = BigDecimal::of($ordered);
        $before = BigDecimal::of($alreadyReturned);
        $after = $before->plus($quantity);

        if (! $received->isPositive() || ! $physical->isPositive() || ! $ordered->isPositive()
            || BigDecimal::of($quantity)->isLessThanOrEqualTo('0') || $before->isNegative()
            || $after->isGreaterThan($physical) || BigDecimal::of($bonus)->isNegative()
            || $received->isGreaterThan($ordered)) {
            throw new InvalidArgumentException('Invalid return quantity allocation.');
        }

        $gross = $received->multipliedBy($unitCost);
        $discount = BigDecimal::of($discount)->multipliedBy($received)->dividedBy($ordered, 12, RoundingMode::HalfUp);
        $landed = BigDecimal::of($landed)->multipliedBy($received)->dividedBy($ordered, 12, RoundingMode::HalfUp);

        $allocate = static fn (BigDecimal $value): BigDecimal => $value->multipliedBy($after)->dividedBy($physical, 4, RoundingMode::HalfUp)
            ->minus($value->multipliedBy($before)->dividedBy($physical, 4, RoundingMode::HalfUp));

        $gross = $allocate($gross);
        $discount = $allocate($discount);
        $landed = $allocate($landed);
        $net = $gross->minus($discount)->plus($landed);
        if ($net->isNegative()) {
            throw new InvalidArgumentException('Allocated return value cannot be negative.');
        }

        return [
            'subtotal' => (string) $gross,
            'discount' => (string) $discount,
            'landed' => (string) $landed,
            'total' => (string) $net,
        ];
    }
}
