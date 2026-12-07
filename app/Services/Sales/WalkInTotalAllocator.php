<?php

namespace App\Services\Sales;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

final class WalkInTotalAllocator
{
    /** @return array<string, string> */
    public static function distribute(array $weights, string $extra): array
    {
        $extra = BigDecimal::of($extra)->toScale(4);
        $total = BigDecimal::zero();
        foreach ($weights as $weight) {
            $value = BigDecimal::of((string) $weight);
            if ($value->isNegative()) {
                throw new InvalidArgumentException('Allocation weights cannot be negative.');
            }
            $total = $total->plus($value);
        }
        if ($extra->isNegative() || (! $extra->isZero() && ! $total->isPositive())) {
            throw new InvalidArgumentException('A positive allocation base is required.');
        }
        $cumulative = BigDecimal::zero();
        $assigned = BigDecimal::zero();
        $result = [];
        foreach ($weights as $id => $weight) {
            $cumulative = $cumulative->plus((string) $weight);
            $next = $total->isZero() ? BigDecimal::zero()->toScale(4)
                : $extra->multipliedBy($cumulative)->dividedBy($total, 4, RoundingMode::HalfUp);
            $result[$id] = (string) $next->minus($assigned)->toScale(4);
            $assigned = $next;
        }

        return $result;
    }
}
