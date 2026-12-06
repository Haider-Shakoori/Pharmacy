<?php

namespace Tests\Unit;

use App\Services\Branches\BranchRefundAllocator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

final class BranchRefundAllocatorTest extends TestCase
{
    public function test_credit_is_reduced_before_original_payment_refund(): void
    {
        $result = (new BranchRefundAllocator())->allocate('150', '100', [
            'cash' => '30',
            'bank' => '50',
            'mobile' => '20',
        ]);

        self::assertSame('100.0000', $result['credit']);
        self::assertSame([
            ['method' => 'credit', 'amount' => '100.0000'],
            ['method' => 'cash', 'amount' => '30.0000'],
            ['method' => 'bank', 'amount' => '20.0000'],
        ], $result['refunds']);
    }

    public function test_over_refund_is_rejected_when_original_methods_cannot_cover_it(): void
    {
        $this->expectException(ValidationException::class);

        (new BranchRefundAllocator())->allocate('100', '0', [
            'cash' => '25',
            'bank' => '25',
            'mobile' => '0',
        ]);
    }
}
