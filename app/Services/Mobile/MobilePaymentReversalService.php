<?php

namespace App\Services\Mobile;

use App\Models\CustomerSettlement;
use App\Models\SupplierPayment;
use App\Services\Accounting\ReverseAccountPayment;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Sync\SyncAccessContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MobilePaymentReversalService
{
    public function __construct(
        private readonly ReverseAccountPayment $reversals,
        private readonly DailyClosingService $closing,
    ) {}

    public function reverse(SyncAccessContext $context, string $key, array $payload): string
    {
        abort_unless(in_array('accounting.manage', $context->permissions, true), 403);
        $data = Validator::make($payload, [
            'kind' => ['required', Rule::in(['customer', 'supplier'])],
            'payment_id' => ['required', 'string', 'max:64'],
            'party_id' => ['required', 'string', 'max:64'],
            'actor_id' => ['required', 'string', Rule::in([(string) $context->userId])],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:500'],
        ])->validate();
        abort_unless($key === 'mobile-reversal:'.$data['kind'].':'.$data['payment_id'], 409);

        return $context->tenant->run(fn () => DB::transaction(function () use ($context, $data): string {
            if ($data['kind'] === 'supplier') {
                $payment = SupplierPayment::query()->where('supplier_id', $data['party_id'])->findOrFail($data['payment_id']);
            } else {
                $payment = CustomerSettlement::query()->whereHas('sale', fn ($q) => $q->where('customer_id', $data['party_id']))->findOrFail($data['payment_id']);
            }
            if ($payment->paymentJournal?->status === 'reversed') {
                return (string) $payment->id;
            }
            if ($this->closing->businessDate() !== $data['business_date']) {
                throw ValidationException::withMessages(['business_date' => 'The pharmacy business day changed. Synchronize and review the reversal again.']);
            }
            $this->reversals->reverse($payment, $data['reason'], $context->userId);

            return (string) $payment->id;
        }));
    }
}
