<?php

namespace App\Services\Branches;

use App\Models\Sale;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Mobile\MobileSyncPullService;
use App\Services\Mobile\MobileSyncPushService;
use App\Services\Sync\SyncAccessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

final class BranchSyncGateway
{
    public function __construct(
        private readonly BranchScopeService $scopes,
        private readonly MobileSyncPullService $pulls,
        private readonly MobileSyncPushService $pushes,
    ) {}

    public function pull(MobileAccessContext $session, string $stream, ?string $cursor, int $limit, ?string $revision, bool $replayBoundary = false): array
    {
        return $this->withinTenant($session, function () use ($session, $stream, $cursor, $limit, $revision, $replayBoundary): array {
            return DB::connection('tenant')->transaction(function () use ($session, $stream, $cursor, $limit, $revision, $replayBoundary): array {
                $scope = $this->checkedScope($session, $revision);
                if ($revision === null) {
                    return $this->pulls->pull($session, $stream, $cursor, $limit, replayBoundary: $replayBoundary);
                }

                $this->assertStream($scope, $stream);
                $binding = hash('sha256', json_encode([
                    'branch_sync_v1', $scope['tenant_id'], $scope['user_id'],
                    (string) $session->activation->id, $stream, $scope['revision'],
                ], JSON_THROW_ON_ERROR));

                return [
                    ...$this->pulls->pull($session, $stream, $cursor, $limit, $scope, $binding, $replayBoundary),
                    'scope_revision' => $scope['revision'],
                    'protocol' => 'branch_sync_v1',
                ];
            });
        });
    }

    public function push(SyncAccessContext $session, array $events, ?string $revision, bool $releasedMobile = false, bool $desktopPurchaseCommands = false): array
    {
        return $this->withinTenant($session, function () use ($session, $events, $revision, $releasedMobile, $desktopPurchaseCommands): array {
            return DB::connection('tenant')->transaction(function () use ($session, $events, $revision, $releasedMobile, $desktopPurchaseCommands): array {
                $scope = $this->checkedScope($session, $revision);
                if ($revision === null) {
                    $results = [];
                    foreach ($events as $event) {
                        if (in_array($event['event_type'], ['purchase.return.v1', 'purchase.correction.v1', 'purchase.correction.complete.v1'], true)) {
                            $results[] = $this->defer($event['idempotency_key'], 'branch_protocol_required', 'A current explicit branch scope is required for purchasing commands.');

                            continue;
                        }
                        $results[] = $this->pushes->push($session, [$event])[0];
                    }

                    return $results;
                }

                $freshSession = new SyncAccessContext(
                    $session->tenant, $session->activation, $session->userId,
                    $session->user, $scope['permissions'],
                );
                $results = [];
                foreach ($events as $event) {
                    $key = $event['idempotency_key'];
                    $payload = $event['payload'];
                    if ($event['event_type'] === 'purchase.correction.complete.v1'
                        && $desktopPurchaseCommands && ! $releasedMobile) {
                        if (config('pharmacy.native_desktop_purchase_commands') !== true
                            || config('pharmacy.branch_management.desktop_offline_grants') !== true
                            || config('pharmacy.native_purchase_correction_v1') !== true
                            || ($payload['scope_revision'] ?? null) !== $revision) {
                            $results[] = $this->defer($key, 'desktop_purchase_contract_disabled', 'Current desktop purchasing authority is required.');

                            continue;
                        }
                        $results[] = app(MobileBranchCommandService::class)->execute($freshSession, $scope, $event);

                        continue;
                    }
                    if (in_array($event['event_type'], ['purchase.return.v1', 'purchase.correction.v1'], true)
                        && $desktopPurchaseCommands && ! $releasedMobile) {
                        if (config('pharmacy.native_desktop_purchase_commands') !== true
                            || config('pharmacy.branch_management.desktop_offline_grants') !== true
                            || ($payload['scope_revision'] ?? null) !== $revision) {
                            $results[] = $this->defer($key, 'desktop_purchase_contract_disabled', 'Retain this purchase command until the current desktop branch contract is authorized.');

                            continue;
                        }
                        $code = app(BranchScopedMobileMutation::class)->rejection($freshSession, $scope, $event);
                        if ($code !== null) {
                            $results[] = $this->defer($key, $code, 'Exact branch references and current permissions are required.');

                            continue;
                        }
                        $results[] = $this->pushes->push($freshSession, [$event], strictBranchScope: true)[0];

                        continue;
                    }
                    // Do not infer branch ownership for legacy purchasing, adjustment,
                    // return, or global master-data mutations. Preserve them for review.
                    if (! in_array($event['event_type'], ['sale.completed', 'sale.walk_in_adjusted.v1'], true)) {
                        if (! $releasedMobile || config('pharmacy.branch_management.mobile_extended_transactions') !== true
                            || config('pharmacy.branch_management.mobile_offline_grants') !== true
                            || config('pharmacy.branch_management.mobile_operations') !== true) {
                            $results[] = $this->defer($key, 'branch_event_not_supported', 'This event requires a branch-aware handler. Keep the original transaction for reconciliation.');

                            continue;
                        }
                        if (in_array($event['event_type'], MobileBranchCommandService::TYPES, true)) {
                            $results[] = app(MobileBranchCommandService::class)->execute($freshSession, $scope, $event);

                            continue;
                        }
                        $code = app(BranchScopedMobileMutation::class)->rejection($freshSession, $scope, $event);
                        if ($code !== null) {
                            $results[] = $this->defer($key, $code, 'The original transaction requires authorized exact branch references and current permissions.');

                            continue;
                        }
                        // The released controller rolls back rejected events, including partial writes.
                        $results[] = $this->pushes->push($freshSession, [$event], strictBranchScope: true)[0];

                        continue;
                    }
                    if (! in_array('pos.sell', $scope['permissions'], true)) {
                        $results[] = $this->defer($key, 'branch_permission_denied', 'The current user cannot post sales.');

                        continue;
                    }
                    $location = $payload['stock_location_id'] ?? null;
                    if (! is_string($location) || ! in_array($location, $scope['location_ids'], true)) {
                        $results[] = $this->defer($key, 'branch_location_denied', 'The original stock location is outside your current branch scope.');

                        continue;
                    }
                    if (($payload['idempotency_key'] ?? null) !== $key
                        || (string) ($payload['cashier_user_id'] ?? '') !== (string) $session->userId) {
                        $results[] = $this->defer($key, 'branch_identity_mismatch', 'The original event identity or cashier does not match this session.');

                        continue;
                    }
                    $existing = Sale::query()->where('idempotency_key', $key)->lockForUpdate()->first();
                    if ($existing !== null && (
                        (string) $existing->stock_location_id !== $location
                        || (int) $existing->created_by !== $session->userId
                        || $existing->status !== 'completed'
                    )) {
                        $results[] = $this->defer($key, 'branch_idempotency_conflict', 'The original transaction key cannot be reconciled with this branch and cashier.');

                        continue;
                    }
                    // The existing sale writer must use the exact, authorized ID.
                    // No fallback to a non-unique stock-location code.
                    unset($payload['stock_location_code']);
                    $event['payload'] = $payload;
                    $results[] = $this->pushes->push($freshSession, [$event], strictBranchScope: true)[0];
                }

                return $results;
            });
        });
    }

    private function checkedScope(SyncAccessContext $session, ?string $revision): array
    {
        $scope = $this->scopes->forUser($session->userId);
        if ($revision === null && $scope['mode'] !== 'all') {
            $this->conflict('branch_protocol_required', 'Refresh branch access and use the branch-aware synchronization protocol.');
        }
        if ($revision !== null && ! hash_equals($scope['revision'], $revision)) {
            $this->conflict('branch_scope_changed', 'Branch access changed. Refresh scope and restart scoped checkpoints; retain pending transactions.');
        }

        return $scope;
    }

    private function assertStream(array $scope, string $stream): void
    {
        if (in_array($stream, ['purchase_invoices', 'supplier_payments'], true)
            && config('pharmacy.native_purchase_return_v1') !== true
            && config('pharmacy.native_purchase_correction_v1') !== true) {
            $this->conflict('branch_stream_not_supported', 'This finance stream is not enabled for native purchasing.');
        }
        $permissions = match ($stream) {
            'branches', 'stock_locations' => [],
            'branch_transfers' => BranchTransferService::PERMISSIONS,
            'medicines', 'inventory' => ['pos.sell', 'inventory.manage', 'medicines.manage', 'purchases.manage'],
            'customers' => ['pos.sell', 'customers.manage'],
            'suppliers' => ['purchases.manage', 'purchases.pay'],
            'sales' => ['pos.sell', 'returns.manage', 'reports.view', 'accounting.manage'],
            'inventory_adjustments', 'stock_movements' => ['inventory.manage', 'inventory.adjust', 'reports.view'],
            'goods_receipts', 'purchase_orders', 'purchase_invoices', 'supplier_payments' => ['purchases.manage', 'purchases.pay', 'accounting.manage', 'reports.view'],
            'customer_settlements' => ['customers.manage', 'pos.sell', 'accounting.manage', 'reports.view'],
            'cashier_shifts', 'daily_closings' => ['daily_closing.perform', 'daily_closing.approve', 'accounting.manage', 'reports.view'],
            'expenses' => ['accounting.manage', 'reports.view'],
            default => null,
        };
        if ($permissions === null) {
            $this->conflict('branch_stream_not_supported', 'This stream has not yet been approved for branch-scoped synchronization.');
        }
        if ($permissions !== [] && array_intersect($permissions, $scope['permissions']) === []) {
            $this->conflict('branch_stream_denied', 'The current user does not have permission to synchronize this stream.');
        }
    }

    public static function filter(Builder $query, string $stream, array $scope): void
    {
        match ($stream) {
            'branches' => $query->whereIn('id', $scope['branch_ids']),
            'stock_locations' => $query->whereIn('id', $scope['location_ids']),
            'inventory' => $query->whereIn('stock_location_id', $scope['location_ids'])
                ->whereIn('branch_id', $scope['branch_ids']),
            'sales', 'inventory_adjustments', 'stock_movements', 'goods_receipts', 'purchase_orders', 'cashier_shifts', 'daily_closings', 'expenses' => $query->whereIn('stock_location_id', $scope['location_ids']),
            'branch_transfers' => $query->where(fn ($q) => $q->whereIn('source_location_id', $scope['location_ids'])->orWhereIn('destination_location_id', $scope['location_ids'])),
            'customer_settlements' => $query->whereHas('sale', fn ($sale) => $sale->whereIn('stock_location_id', $scope['location_ids'])),
            'purchase_invoices' => $query->whereHas('goodsReceipt', fn ($receipt) => $receipt->whereIn('stock_location_id', $scope['location_ids'])),
            'supplier_payments' => $query->whereIn('stock_location_id', $scope['location_ids'])
                ->whereHas('invoice.goodsReceipt', fn ($receipt) => $receipt->whereIn('stock_location_id', $scope['location_ids'])),
            // Shared tenant directories are intentional; their financial
            // documents above always require persisted branch ownership.
            'medicines', 'customers', 'suppliers' => $query,
            default => throw new \LogicException('No branch synchronization policy for stream.'),
        };
    }

    private function defer(string $key, string $code, string $message): array
    {
        return [
            'idempotency_key' => $key,
            'status' => 'rejected',
            'code' => $code,
            'message' => $message,
            'retryable' => true,
            'requires_reconciliation' => true,
        ];
    }

    private function conflict(string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], 409));
    }

    private function withinTenant(SyncAccessContext $session, callable $callback): mixed
    {
        // Released mobile authority already holds the exact tenant connection
        // and both transaction locks. Do not reinitialize it mid-operation.
        if (tenancy()->initialized && (string) tenancy()->tenant->id === (string) $session->tenant->id) {
            return $callback();
        }
        $previous = tenant();
        tenancy()->initialize($session->tenant);
        try {
            return $callback();
        } finally {
            if ($previous) {
                tenancy()->initialize($previous);
            } else {
                tenancy()->end();
            }
        }
    }
}
