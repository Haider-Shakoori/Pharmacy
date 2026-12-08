<?php

namespace App\Services\Mobile;

use App\Models\CashierShift;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Sync\SyncAccessContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MobileCashierShiftService
{
    public function __construct(private readonly DailyClosingService $closing) {}

    public function post(SyncAccessContext $context, string $key, array $payload): string
    {
        abort_unless(in_array('daily_closing.perform', $context->permissions, true), 403);
        $data = Validator::make($payload, [
            'idempotency_key' => ['required', 'uuid', Rule::in([$key])],
            'actor_id' => ['required', 'string', Rule::in([(string) $context->userId])],
            'operation' => ['required', Rule::in(['open', 'close', 'finalize'])],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'stock_location_id' => ['required_if:operation,open,finalize', 'nullable', 'string', 'max:64'],
            'shift_id' => ['required_if:operation,close', 'nullable', 'string', 'max:64'],
            'cash' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ])->validate();
        ksort($data);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return $context->tenant->run(fn () => DB::transaction(function () use ($context, $data, $key, $hash): string {
            $user = User::query()->where('is_active', true)->lockForUpdate()->findOrFail($context->userId);
            DB::table('mobile_shift_request_receipts')->insertOrIgnore([
                'idempotency_key' => $key, 'actor_id' => $context->userId, 'payload_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $receipt = DB::table('mobile_shift_request_receipts')->where('idempotency_key', $key)->lockForUpdate()->first();
            abort_unless($receipt && (int) $receipt->actor_id === $context->userId && hash_equals($receipt->payload_hash, $hash), 409);
            if ($receipt->shift_id !== null) {
                return (string) $receipt->shift_id;
            }
            if ($this->closing->businessDate() !== $data['business_date']) {
                throw ValidationException::withMessages(['business_date' => 'Pharmacy business day changed. Synchronize and review.']);
            }
            if ($data['operation'] === 'open') {
                $location = StockLocation::query()->where('is_active', true)->findOrFail($data['stock_location_id']);
                $shift = $this->closing->openShift($user, $location, (string) $data['cash']);
            } elseif ($data['operation'] === 'finalize') {
                $location = StockLocation::query()->where('is_active', true)->findOrFail($data['stock_location_id']);
                $shift = $this->closing->finalize($location, $user, (string) $data['cash'], $data['notes'] ?? null);
            } else {
                $shift = CashierShift::query()->where('user_id', $context->userId)->lockForUpdate()->findOrFail($data['shift_id']);
                if ($shift->business_date->toDateString() !== $data['business_date']) {
                    throw ValidationException::withMessages(['shift_id' => 'An older shift needs reconciliation on the web.']);
                }
                $shift = $this->closing->closeShift($shift, $user, (string) $data['cash'], $data['notes'] ?? null);
            }
            DB::table('mobile_shift_request_receipts')->where('idempotency_key', $key)->update(['shift_id' => $shift->id, 'updated_at' => now()]);

            return (string) $shift->id;
        }));
    }
}
