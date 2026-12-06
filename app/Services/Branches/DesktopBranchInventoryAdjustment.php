<?php

namespace App\Services\Branches;

use App\Models\Branch;
use App\Models\InventoryAdjustment;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Desktop-only exact-ID adjustment protocol. Legacy code/number matching is intentionally unavailable. */
final class DesktopBranchInventoryAdjustment
{
    public const PROTOCOL = 'branch_inventory_adjustment_v1';

    public function __construct(
        private readonly InventoryAdjustmentService $adjustments,
        private readonly BranchScopeService $scopes,
    ) {}

    public function push(SyncAccessContext $session, array $scope, string $key, array $payload): array
    {
        if ($session->activation->platform !== 'windows'
            || ! in_array('inventory.adjust', $scope['permissions'], true)) {
            return $this->defer($key, 'branch_permission_denied');
        }

        $tenant = (string) $session->tenant->id;
        $actor = (string) $session->userId;
        if (($payload['tenant_id'] ?? null) !== $tenant || ($payload['actor_user_id'] ?? null) !== $actor
            || $scope['tenant_id'] !== $tenant || $scope['user_id'] !== $actor
            || ! $this->isCurrentActivation($session)) {
            return $this->defer($key, 'branch_identity_mismatch');
        }

        $branch = $payload['branch_id'] ?? null;
        $location = $payload['stock_location_id'] ?? null;
        $batchId = $payload['server_product_batch_id'] ?? null;
        $local = $payload['local_id'] ?? null;
        if (($payload['protocol'] ?? null) !== self::PROTOCOL || ! is_string($batchId) || ! Str::isUlid($batchId)
            || ! is_string($local) || ! Str::isUuid($local) || ($payload['idempotency_key'] ?? null) !== $key
            || $key !== 'inventory-adjustment:'.$local.':posted') {
            return $this->defer($key, 'branch_adjustment_identity_required');
        }
        if (! is_string($branch) || ! is_string($location)
            || ! in_array($branch, $scope['branch_ids'], true) || ! in_array($location, $scope['location_ids'], true)) {
            return $this->defer($key, 'branch_location_denied');
        }

        $quantity = $payload['quantity_delta'] ?? null;
        $reasonCode = $payload['reason_code'] ?? null;
        $reason = $payload['reason'] ?? null;
        if (! is_string($quantity) || preg_match('/\A-?[0-9]{1,9}(?:\.[0-9]{1,4})?\z/', $quantity) !== 1
            || ! is_string($reasonCode) || preg_match('/\A[a-z0-9][a-z0-9_-]{0,49}\z/', $reasonCode) !== 1
            || ! is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 500) {
            return $this->defer($key, 'branch_adjustment_invalid');
        }
        $quantity = (string) BigDecimal::of($quantity)->toScale(4);
        if ($quantity === '0.0000') {
            return $this->defer($key, 'branch_adjustment_invalid');
        }
        $reason = trim($reason);
        $activation = (string) $session->activation->id;
        // Same local operation key across every location/actor in the tenant. A change
        // to branch, batch, actor, activation, or contents is a conflict, never a new write.
        // Reuse the original unique movement key so a previously synchronized
        // legacy record cannot be applied a second time by this protocol.
        $storageKey = $key;
        $digest = hash('sha256', json_encode([
            self::PROTOCOL, $tenant, $actor, $activation, $branch, $location, $batchId, $local,
            $key, $quantity, $reasonCode, $reason,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::connection('tenant')->transaction(function () use (
                $session, $scope, $key, $branch, $location, $batchId, $local, $quantity, $reasonCode, $reason, $storageKey, $digest
            ): array {
                $activeBranch = Branch::query()->whereKey($branch)->where('is_active', true)->lockForUpdate()->first();
                $activeLocation = StockLocation::query()->whereKey($location)->where('branch_id', $branch)
                    ->where('is_active', true)->lockForUpdate()->first();
                if ($activeBranch === null || $activeLocation === null) {
                    return $this->defer($key, 'branch_location_denied');
                }

                $batch = ProductBatch::query()->whereKey($batchId)->where('branch_id', $branch)
                    ->where('stock_location_id', $location)->lockForUpdate()->first();
                if ($batch === null || (string) $batch->id !== $batchId) {
                    return $this->defer($key, 'branch_adjustment_batch_mismatch');
                }

                $movement = StockMovement::query()->where('idempotency_key', $storageKey)->lockForUpdate()->first();
                if ($movement !== null) {
                    $adjustment = InventoryAdjustment::query()->whereKey($movement->source_id)
                        ->where('stock_location_id', $location)->where('status', 'posted')
                        ->where('created_by', $session->userId)->lockForUpdate()->first();
                    if ($adjustment === null || ! $this->matchesMovement($movement, $session, $branch, $location, $batchId, $quantity)
                        || ! $this->matchesAdjustment($adjustment, $movement, $session, $location, $batchId, $quantity, $reasonCode, $reason)
                        || ! is_string($movement->metadata['desktop_branch_request_sha256'] ?? null)
                        || ! hash_equals($movement->metadata['desktop_branch_request_sha256'], $digest)) {
                        return $this->defer($key, 'branch_idempotency_conflict');
                    }

                    $this->assertStillAuthorized($session, $scope, $branch, $location);

                    return $this->accepted($key, $local, $adjustment);
                }

                $adjustment = $this->adjustments->post(
                    $batch, $quantity, $reasonCode, $reason, $session->userId, $storageKey,
                    desktopBranchRequestDigest: $digest,
                );
                $movement = StockMovement::query()->where('idempotency_key', $storageKey)->lockForUpdate()->first();
                if ($movement === null || $movement->source_id !== $adjustment->id
                    || ! $this->matchesMovement($movement, $session, $branch, $location, $batchId, $quantity)
                    || ! $this->matchesAdjustment($adjustment, $movement, $session, $location, $batchId, $quantity, $reasonCode, $reason)
                    || ! is_string($movement->metadata['desktop_branch_request_sha256'] ?? null)
                    || ! hash_equals($movement->metadata['desktop_branch_request_sha256'], $digest)) {
                    throw new DomainException('branch_adjustment_binding_failed');
                }
                $this->assertStillAuthorized($session, $scope, $branch, $location);

                return $this->accepted($key, $local, $adjustment);
            });
        } catch (UniqueConstraintViolationException) {
            // The nested transaction has rolled back, including stock and accounting.
            // Do not acknowledge another actor or attempt; an exact retry can resolve it.
            return $this->defer($key, 'branch_idempotency_conflict');
        } catch (ValidationException) {
            return $this->defer($key, 'branch_adjustment_invalid');
        } catch (DomainException $exception) {
            return $this->defer($key, $exception->getMessage() === 'branch_scope_changed'
                ? 'branch_scope_changed' : 'branch_adjustment_binding_failed');
        }
    }

    private function isCurrentActivation(SyncAccessContext $session): bool
    {
        $activation = $session->activation->fresh();

        return $activation !== null && $activation->platform === 'windows' && $activation->revoked_at === null
            && (int) $activation->current_user_id === $session->userId
            && $activation->session_version === $session->activation->session_version
            && $activation->session_expires_at !== null && $activation->session_expires_at->isFuture();
    }

    private function assertStillAuthorized(SyncAccessContext $session, array $scope, string $branch, string $location): void
    {
        $current = $this->scopes->forUser($session->userId);
        if (! hash_equals($scope['revision'], $current['revision'])
            || ! in_array('inventory.adjust', $current['permissions'], true)
            || ! in_array($branch, $current['branch_ids'], true) || ! in_array($location, $current['location_ids'], true)
            || ! $this->isCurrentActivation($session)) {
            throw new DomainException('branch_scope_changed');
        }
    }

    private function matchesMovement(
        StockMovement $movement, SyncAccessContext $session, string $branch, string $location, string $batch, string $quantity,
    ): bool {
        return $movement->source_type === InventoryAdjustment::class && $movement->movement_type === 'adjustment'
            && (int) $movement->actor_id === $session->userId && $movement->product_batch_id === $batch
            && $movement->branch_id === $branch && $movement->stock_location_id === $location
            && $movement->quantity_delta === $quantity;
    }

    private function matchesAdjustment(
        InventoryAdjustment $adjustment, StockMovement $movement, SyncAccessContext $session,
        string $location, string $batch, string $quantity, string $reasonCode, string $reason,
    ): bool {
        if ($adjustment->stock_location_id !== $location || $adjustment->status !== 'posted'
            || (int) $adjustment->created_by !== $session->userId || (int) $adjustment->posted_by !== $session->userId
            || $adjustment->reason_code !== $reasonCode || $adjustment->notes !== $reason) {
            return false;
        }

        $lines = $adjustment->lines()->lockForUpdate()->limit(2)->get();
        $line = $lines->first();

        return $lines->count() === 1 && $line->id === $movement->source_line_id
            && $line->product_batch_id === $batch && $line->quantity_delta === $quantity && $line->reason === $reason;
    }

    private function accepted(string $key, string $local, InventoryAdjustment $adjustment): array
    {
        return [
            'idempotency_key' => $key, 'status' => 'accepted', 'aggregate_type' => 'inventory_adjustment',
            'local_id' => $local, 'server_id' => $adjustment->id, 'number' => $adjustment->number,
            'server_updated_at' => $adjustment->updated_at?->toISOString(),
        ];
    }

    private function defer(string $key, string $code): array
    {
        return [
            'idempotency_key' => $key, 'status' => 'rejected', 'code' => $code,
            'message' => 'Keep the original adjustment for reconciliation. The server did not accept this attempt.',
            'retryable' => true, 'requires_reconciliation' => true,
        ];
    }
}
