<?php

namespace App\Services\Branches;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** Deterministic debt-first allocation; all inputs come from locked server rows. */
final class BranchRefundAllocator
{
    public function allocate(string $total, string $due, array $available): array
    {
        $remaining = BigDecimal::of($total)->toScale(4, RoundingMode::Unnecessary);
        $debt = BigDecimal::of($due);
        if ($remaining->isLessThanOrEqualTo(0) || $debt->isNegative()) {
            throw ValidationException::withMessages(['sale_id' => 'Invalid return balance.']);
        }
        $refunds = [];
        $credit = $remaining->isLessThan($debt) ? $remaining : $debt;
        if ($credit->isPositive()) {
            $refunds[] = ['method' => 'credit', 'amount' => (string) $credit];
            $remaining = $remaining->minus($credit);
        }
        foreach (['cash', 'bank', 'mobile'] as $method) {
            $capacity = BigDecimal::of((string) ($available[$method] ?? '0'));
            if ($capacity->isNegative()) {
                throw ValidationException::withMessages(['sale_id' => 'Prior refunds need reconciliation.']);
            }
            $amount = $remaining->isLessThan($capacity) ? $remaining : $capacity;
            if ($amount->isPositive()) {
                $refunds[] = ['method' => $method, 'amount' => (string) $amount];
                $remaining = $remaining->minus($amount);
            }
        }
        if (! $remaining->isZero()) {
            throw ValidationException::withMessages(['sale_id' => 'Return exceeds the remaining original payment amounts.']);
        }

        return ['refunds' => $refunds, 'credit' => (string) $credit];
    }
}
