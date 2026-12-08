<?php

namespace Tests\Unit;

use App\Services\Purchasing\PurchaseReturnSettlement;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PurchaseReturnSettlementTest extends TestCase
{
    #[DataProvider('settlements')]
    public function test_it_calculates_return_and_paid_excess_exactly(string $total, string $paid, string $returned, array $expected): void
    {
        self::assertSame($expected, PurchaseReturnSettlement::calculate($total, $paid, $returned));
    }

    public static function settlements(): array
    {
        return [
            'unpaid' => ['10000', '0', '2000', ['excess' => '0.0000', 'total' => '8000.0000', 'paid' => '0.0000', 'due' => '8000.0000']],
            'partial' => ['10000', '5000', '2000', ['excess' => '0.0000', 'total' => '8000.0000', 'paid' => '5000.0000', 'due' => '3000.0000']],
            'exceeds outstanding' => ['10000', '9000', '2000', ['excess' => '1000.0000', 'total' => '8000.0000', 'paid' => '8000.0000', 'due' => '0.0000']],
            'paid' => ['10000', '10000', '2000', ['excess' => '2000.0000', 'total' => '8000.0000', 'paid' => '8000.0000', 'due' => '0.0000']],
            'full return' => ['10000', '10000', '10000', ['excess' => '10000.0000', 'total' => '0.0000', 'paid' => '0.0000', 'due' => '0.0000']],
            'fractional' => ['10.1234', '9.1234', '1.1234', ['excess' => '0.1234', 'total' => '9.0000', 'paid' => '9.0000', 'due' => '0.0000']],
        ];
    }

    public function test_it_rejects_a_return_above_invoice_total(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PurchaseReturnSettlement::calculate('100', '20', '101');
    }

    public function test_it_rejects_an_inconsistent_paid_total(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PurchaseReturnSettlement::calculate('100', '101', '20');
    }
}
