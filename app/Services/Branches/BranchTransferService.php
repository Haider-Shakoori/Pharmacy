<?php

namespace App\Services\Branches;

use App\Models\BranchStockTransfer;
use App\Models\BranchStockTransferEvent;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\Inventory\StockMovementService;
use App\Support\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class BranchTransferService
{
    public const PERMISSIONS = ['transfers.request', 'transfers.approve', 'transfers.dispatch', 'transfers.receive'];

    public function __construct(private readonly BranchAccessPolicy $policy, private readonly StockMovementService $stock, private readonly TenantContext $tenant) {}

    public function visible(User $user): Builder
    {
        $this->tenant->tenant();
        if (! $user->is_active || ! $user->hasAnyPermission(self::PERMISSIONS)) {
            throw new AuthorizationException('Transfer access denied.');
        }

        $ids = $this->policy->locations($user)->pluck('id');

        return BranchStockTransfer::query()->where(fn ($q) => $q->whereIn('source_location_id', $ids)->orWhereIn('destination_location_id', $ids));
    }

    public function request(int $actorId, array $input, string $key): BranchStockTransfer
    {
        $this->validateKey($key);
        $data = Validator::make($input, [
            'source_location_id' => ['required', 'string', 'max:26'],
            'destination_location_id' => ['required', 'string', 'max:26', 'different:source_location_id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.source_batch_id' => ['required', 'string', 'max:26', 'distinct:strict'],
            'lines.*.quantity' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,4})?$/', 'numeric', 'gt:0'],
        ])->validate();
        $lines = collect($data['lines'])->mapWithKeys(fn ($line) => [$line['source_batch_id'] => (string) BigDecimal::of($line['quantity'])->toScale(4)])->sortKeys()->all();
        $payload = ['source_location_id' => $data['source_location_id'], 'destination_location_id' => $data['destination_location_id'], 'notes' => $data['notes'] ?? null, 'lines' => $lines];

        return DB::connection('tenant')->transaction(function () use ($actorId, $key, $payload): BranchStockTransfer {
            $actor = $this->actor($actorId, 'request');
            $this->policy->assertLocation($actor, $payload['source_location_id']);
            if ($previous = $this->replay($actor, $key, 'request', $payload)) {
                return $previous;
            }
            [$source,$destination] = $this->locations($payload['source_location_id'], $payload['destination_location_id']);
            $transfer = BranchStockTransfer::query()->create([
                'source_location_id' => $source->id, 'destination_location_id' => $destination->id,
                'status' => 'requested', 'created_by' => $actor->id, 'notes' => $payload['notes'],
            ]);
            foreach ($payload['lines'] as $batchId => $quantity) {
                $batch = ProductBatch::query()->whereKey($batchId)->where('stock_location_id', $source->id)->where('branch_id', $source->branch_id)->lockForUpdate()->first();
                $this->require($batch !== null && $batch->isSellable() && BigDecimal::of($batch->available_quantity)->isGreaterThanOrEqualTo($quantity), 'The requested batch is not eligible or has insufficient stock.');
                $transfer->lines()->create(['source_batch_id' => $batch->id, 'quantity' => $quantity]);
            }
            $this->event($transfer, $actor, $key, 'request', $payload);

            return $transfer->load('lines');
        });
    }

    public function transition(int $actorId, string $transferId, string $action, string $key, array $receipts = []): BranchStockTransfer
    {
        $this->validateKey($key);
        $this->require(in_array($action, ['approve', 'dispatch', 'receive', 'cancel'], true), 'Invalid transfer action.');
        $normalized = [];
        if ($action === 'receive') {
            $data = Validator::make(['lines' => $receipts], [
                'lines' => ['required', 'array', 'min:1', 'max:100'],
                'lines.*.line_id' => ['required', 'string', 'max:26', 'distinct:strict'],
                'lines.*.quantity' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,4})?$/', 'numeric', 'gt:0'],
            ])->validate();
            $normalized = collect($data['lines'])->mapWithKeys(fn ($line) => [$line['line_id'] => (string) BigDecimal::of($line['quantity'])->toScale(4)])->sortKeys()->all();
        } else {
            $this->require($receipts === [], 'Unexpected receipt quantities.');
        }
        $payload = ['transfer_id' => $transferId, 'lines' => $normalized];

        return DB::connection('tenant')->transaction(function () use ($actorId, $transferId, $action, $key, $payload): BranchStockTransfer {
            $actor = $this->actor($actorId, $action === 'cancel' ? 'approve' : $action);
            $transfer = $this->visible($actor)->whereKey($transferId)->lockForUpdate()->firstOrFail();
            $this->policy->assertLocation($actor, $action === 'receive' ? $transfer->destination_location_id : $transfer->source_location_id);
            if ($action === 'approve' || $action === 'cancel') {
                $this->policy->assertLocation($actor, $transfer->destination_location_id);
            }
            if ($previous = $this->replay($actor, $key, $action, $payload)) {
                return $previous;
            }
            if ($action === 'approve' || $action === 'cancel') {
                $this->require(in_array($transfer->status, $action === 'approve' ? ['requested'] : ['requested', 'approved'], true), 'Transfer state does not allow this action.');
                $transfer->update(['status' => $action === 'approve' ? 'approved' : 'cancelled']);
            } else {
                [$source,$destination] = $this->locations($transfer->source_location_id, $transfer->destination_location_id);
                $lines = $transfer->lines()->orderBy('source_batch_id')->lockForUpdate()->get();
                if ($action === 'dispatch') {
                    $this->require($transfer->status === 'approved', 'Only approved transfers can be dispatched.');
                    foreach ($lines as $line) {
                        $batch = ProductBatch::query()->whereKey($line->source_batch_id)->where('stock_location_id', $source->id)->where('branch_id', $source->branch_id)->lockForUpdate()->first();
                        $this->require($batch !== null && $batch->isSellable() && BigDecimal::of($batch->available_quantity)->isGreaterThanOrEqualTo($line->quantity), 'Source stock changed or is no longer eligible.');
                        $snapshot = $batch->only(['medicine_id', 'supplier_id', 'purchase_order_id', 'goods_receipt_id', 'batch_number', 'batch_key', 'purchase_cost', 'sale_price']);
                        $snapshot['manufactured_at'] = $batch->manufactured_at?->toDateString();
                        $snapshot['expires_at'] = $batch->expires_at?->toDateString();
                        $line->update(['batch_snapshot' => $snapshot]);
                        $this->stock->record($batch, (string) BigDecimal::of($line->quantity)->negated(), 'transfer_out', 'branch_stock_transfer', $transfer->id, 'transfer:out:'.$line->id, $actor->id, $line->id, unitCost: $batch->purchase_cost);
                    }
                    $transfer->update(['status' => 'in_transit']);
                } else {
                    $this->require(in_array($transfer->status, ['in_transit', 'partially_received'], true), 'Only dispatched stock can be received.');
                    foreach ($payload['lines'] as $lineId => $quantity) {
                        $line = $lines->firstWhere('id', $lineId);
                        $this->require($line !== null && $line->batch_snapshot !== null, 'Unknown transfer line.');
                        $received = BigDecimal::of($line->received_quantity)->plus($quantity);
                        $this->require($received->isLessThanOrEqualTo($line->quantity), 'Receipt exceeds dispatched quantity.');
                        $snapshot = $line->batch_snapshot;
                        if ($line->destination_batch_id === null) {
                            // A separate destination lot preserves exact historical cost and provenance.
                            $batch = ProductBatch::query()->create([
                                ...$snapshot, 'branch_id' => $destination->branch_id, 'stock_location_id' => $destination->id,
                                'batch_key' => 'transfer:'.$line->id, 'status' => 'quarantined',
                                'received_quantity' => 0, 'available_quantity' => 0,
                            ]);
                        } else {
                            $batch = ProductBatch::query()->whereKey($line->destination_batch_id)->where('stock_location_id', $destination->id)->lockForUpdate()->firstOrFail();
                        }
                        // Receipt never releases a quarantined, recalled, damaged or expired lot.
                        // Check source status too, since recalls can occur during transit.
                        $origin = ProductBatch::query()->lockForUpdate()->findOrFail($line->source_batch_id);
                        $safe = in_array($origin->status, ['active', 'depleted'], true) && ! $origin->isExpired() && ! $batch->isExpired();
                        if ($line->destination_batch_id === null && $safe) {
                            $batch->update(['status' => 'active']);
                        } elseif (! $safe && in_array($batch->status, ['active', 'depleted'], true)) {
                            $batch->update(['status' => 'quarantined']);
                        }
                        $batch->update(['received_quantity' => (string) BigDecimal::of($batch->received_quantity)->plus($quantity)]);
                        $this->stock->record($batch, $quantity, 'transfer_in', 'branch_stock_transfer', $transfer->id, 'transfer:in:'.hash('sha256', $key.':'.$lineId), $actor->id, $lineId, unitCost: $snapshot['purchase_cost']);
                        $line->update(['destination_batch_id' => $batch->id, 'received_quantity' => (string) $received]);
                    }
                    $complete = $lines->every(fn ($line) => BigDecimal::of($line->received_quantity)->isEqualTo($line->quantity));
                    $transfer->update(['status' => $complete ? 'received' : 'partially_received']);
                }
            }
            $transfer->touch();
            $this->event($transfer, $actor, $key, $action, $payload);

            return $transfer->load('lines');
        });
    }

    private function actor(int $id, string $action): User
    {
        $this->tenant->tenant();
        $user = User::query()->whereKey($id)->where('is_active', true)->lockForUpdate()->first();
        if (! $user || ! $user->hasPermission('transfers.'.$action)) {
            throw new AuthorizationException('Transfer action denied.');
        }

        return $user;
    }

    private function locations(string $sourceId, string $destinationId): array
    {
        $rows = StockLocation::query()->whereIn('id', [$sourceId, $destinationId])->where('is_active', true)->whereHas('branch', fn ($q) => $q->where('is_active', true))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $source = $rows->get($sourceId);
        $destination = $rows->get($destinationId);
        $this->require($source !== null && $destination !== null && $source->branch_id !== $destination->branch_id, 'Choose active locations in different branches.');

        return [$source, $destination];
    }

    private function replay(User $actor, string $key, string $action, array $payload): ?BranchStockTransfer
    {
        $existing = BranchStockTransferEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($existing === null) {
            return null;
        }
        $this->require((int) $existing->actor_id === (int) $actor->id && $existing->action === $action && hash_equals($existing->request_hash, $this->hash($payload)), 'Transfer action key is already used.');

        return $this->visible($actor)->whereKey($existing->branch_stock_transfer_id)->firstOrFail()->load('lines');
    }

    private function event(BranchStockTransfer $transfer, User $actor, string $key, string $action, array $payload): void
    {
        // Hold a tenant-local sequence row until commit. Every committed change
        // receives a new sequence even if several actions share one timestamp.
        $sequence = (int) DB::table('branch_transfer_sequences')->where('id', 1)->lockForUpdate()->sole()->last_sequence + 1;
        DB::table('branch_transfer_sequences')->where('id', 1)->update(['last_sequence' => $sequence]);
        $transfer->forceFill(['change_sequence' => $sequence])->save();
        $transfer->events()->create(['actor_id' => $actor->id, 'action' => $action, 'idempotency_key' => $key, 'request_hash' => $this->hash($payload), 'payload' => $payload]);
    }

    private function hash(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function validateKey(string $key): void
    {
        $this->require(preg_match('/^[A-Za-z0-9:_-]{1,100}$/D', $key) === 1, 'A valid transfer action key is required.');
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['transfer' => $message]);
        }
    }
}
