<?php

namespace App\Services\Purchasing;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

final class PurchaseReturnSettlement
{
    public static function calculate(string $total, string $paid, string $returned): array
    {
        $total = BigDecimal::of($total)->toScale(4);
        $paid = BigDecimal::of($paid)->toScale(4);
        $returned = BigDecimal::of($returned)->toScale(4);

        if ($total->isNegative() || $paid->isNegative() || $paid->isGreaterThan($total)
            || $returned->isNegative() || $returned->isGreaterThan($total)) {
            throw new InvalidArgumentException('Invalid purchase return settlement.');
        }

        $due = $total->minus($paid);
        $excess = $returned->isGreaterThan($due) ? $returned->minus($due) : BigDecimal::zero()->toScale(4);
        $netTotal = $total->minus($returned);
        $netPaid = $paid->minus($excess);

        return [
            'excess' => (string) $excess,
            'total' => (string) $netTotal,
            'paid' => (string) $netPaid,
            'due' => (string) $netTotal->minus($netPaid),
        ];
    }
}
