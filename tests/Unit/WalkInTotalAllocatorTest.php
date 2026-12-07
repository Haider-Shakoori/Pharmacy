<?php

namespace Tests\Unit;

use App\Services\Sales\WalkInTotalAllocator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class WalkInTotalAllocatorTest extends TestCase
{
    public function test_proportional_walk_in_increase(): void
    {
        self::assertSame(['a' => '10.0000', 'b' => '6.0000', 'c' => '4.0000'],
            WalkInTotalAllocator::distribute(['a' => '240', 'b' => '144', 'c' => '96'], '20'));
    }

    public function test_rounding_preserves_the_exact_total(): void
    {
        self::assertSame(['0.0033', '0.0034', '0.0033'], WalkInTotalAllocator::distribute(['1', '1', '1'], '0.0100'));
    }

    public function test_no_percentage_ceiling_and_zero_weight(): void
    {
        self::assertSame(['0.0000', '1000.0000'], WalkInTotalAllocator::distribute(['0', '1'], '1000'));
    }

    public function test_rejects_negative_uplift(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WalkInTotalAllocator::distribute(['10'], '-1');
    }

    public function test_rejects_positive_uplift_without_positive_weights(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WalkInTotalAllocator::distribute(['0'], '1');
    }
}
