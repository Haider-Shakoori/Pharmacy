<?php

namespace App\Services\Branches;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Validator;

/** Deterministic debt-first allocation; all inputs come from locked server rows. */
final class BranchRefundAllocator
{
    private function invalid(string $message): never
    {
        $validator = new Validator(new Translator(new ArrayLoader(), 'en'), [], []);
        $exception = new ValidationException($validator);
        $exception->errorBag = 'default';
        throw $exception;
    }

    private function money(BigDecimal $value): string
    {
        return (string) $value->toScale(4, RoundingMode::HalfUp);
    }

    public function allocate(string $total, string $due, array $available): array
    {
        $remaining = BigDecimal::of($total)->toScale(4, RoundingMode::Unnecessary);
        $debt = BigDecimal::of($due);
        if ($remaining->isLessThanOrEqualTo(0) || $debt->isNegative()) {
            $this->invalid('Invalid return balance.');
        }
        $refunds = [];
        $credit = $remaining->isLessThan($debt) ? $remaining : $debt;
        if ($credit->isPositive()) {
            $refunds[] = ['method' => 'credit', 'amount' => $this->money($credit)];
            $remaining = $remaining->minus($credit);
        }
        foreach (['cash', 'bank', 'mobile'] as $method) {
            $capacity = BigDecimal::of((string) ($available[$method] ?? '0'));
            if ($capacity->isNegative()) {
                $this->invalid('Prior refunds need reconciliation.');
            }
            $amount = $remaining->isLessThan($capacity) ? $remaining : $capacity;
            if ($amount->isPositive()) {
                $refunds[] = ['method' => $method, 'amount' => $this->money($amount)];
                $remaining = $remaining->minus($amount);
            }
        }
        if (! $remaining->isZero()) {
            $this->invalid('Return exceeds the remaining original payment amounts.');
        }

        return ['refunds' => $refunds, 'credit' => $this->money($credit)];
    }
}
