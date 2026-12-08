<?php

namespace Tests\Unit;

use App\Services\Purchasing\PurchaseReturnCostAllocation;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PurchaseReturnCostAllocationTest extends TestCase
{
    public function test_discount_and_bonus_units_share_original_cost(): void
    {
        self::assertSame(
            ['subtotal' => '100.0000', 'discount' => '20.0000', 'landed' => '0.0000', 'total' => '80.0000'],
            PurchaseReturnCostAllocation::calculate('10', '2', '10', '12', '24', '0', '0', '10'),
        );
    }

    public function test_partial_returns_allocate_rounding_without_losing_value(): void
    {
        $first = PurchaseReturnCostAllocation::calculate('3', '0', '3', '1', '1', '0', '0', '1');
        $second = PurchaseReturnCostAllocation::calculate('3', '0', '3', '1', '1', '0', '1', '1');
        $third = PurchaseReturnCostAllocation::calculate('3', '0', '3', '1', '1', '0', '2', '1');
        self::assertSame('0.6667', $first['total']);
        self::assertSame('0.6666', $second['total']);
        self::assertSame('0.6667', $third['total']);
    }

    public function test_landed_cost_component_is_allocated_proportionally(): void
    {
        self::assertSame(
            ['subtotal' => '50.0000', 'discount' => '5.0000', 'landed' => '10.0000', 'total' => '55.0000'],
            PurchaseReturnCostAllocation::calculate('10', '0', '10', '10', '10', '20', '0', '5'),
        );
    }

    public function test_quantity_cannot_exceed_original_physical_units(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PurchaseReturnCostAllocation::calculate('10', '2', '10', '12', '24', '0', '10', '3');
    }
}
