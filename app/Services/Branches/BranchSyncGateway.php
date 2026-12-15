<?php

namespace App\Services\Branches;

use App\Models\Sale;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Mobile\MobileSyncPullService;
use App\Services\Mobile\MobileSyncPushService;
use App\Services\Sync\SyncAccessContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use LogicException;

final class BranchSyncGateway
{
    public function __construct(
        private readonly BranchScopeService $scopes,
        private readonly MobileSyncPullService $pulls,
        private readonly MobileSyncPushService $pushes,
        private readonly DesktopBranchInventoryAdjustment $desktopAdjustments,
    ) {}

    public function pull(MobileAccessContext $session, string $stream, ?string $cursor, int $limit, ?string $revision, bool $replayBoundary = false, bool $releasedMobile = false, bool $releasedWindows = false): array
    {
        return $this->withinTenant($session, function () use ($session, $stream, $cursor, $limit, $revision, $replayBoundary, $releasedMobile, $releasedWindows): array {
            return $this->withinSyncTransaction($releasedMobile || $releasedWindows, function () use ($session, $stream, $cursor, $limit, $revision, $replayBoundary, $releasedMobile): array {
                $scope = $this->checkedScope($session, $revision);
                if ($revision === null) {
                    return $this->pulls->pull($session, $stream, $cursor, $limit, replayBoundary: $replayBoundary);
                }

                $this->assertStream($scope, $stream, $releasedMobile);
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

    public function push(SyncAccessContext $session, array $events, ?string $revision, bool $desktop = false, bool $releasedMobile = false, bool $releasedWindows = false): array
    {
        if ($releasedMobile && ($desktop || count($events) !== 1)) {
            throw new LogicException('Released mobile synchronization requires one event per authorized transaction.');
        }

        if ($releasedWindows && (! $desktop || $releasedMobile || count($events) !== 1 || $revision === null)) {
            throw new LogicException('Released Windows synchronization requires one scoped event per authorized transaction.');
        }

        return $this->withinTenant($session, function () use ($session, $events, $revision, $desktop, $releasedMobile, $releasedWindows): array {
            return $this->withinSyncTransaction($releasedMobile || $releasedWindows, function () use ($session, $events, $revision, $desktop, $releasedMobile, $releasedWindows): array {
                $scope = $this->checkedScope($session, $revision);
                if ($revision === null) {
                    if (! $desktop || ! collect($events)->contains(fn (array $event): bool => $this->isDesktopScopedAdjustment($event))) {
                        return $this->pushes->push($session, $events);
                    }

                    return array_map(fn (array $event): array => $this->isDesktopScopedAdjustment($event)
                        ? $this->defer($event['idempotency_key'], 'branch_protocol_required', 'Refresh branch scope; retain the original adjustment.')
                        : $this->pushes->push($session, [$event])[0], $events);
                }

                $freshSession = new SyncAccessContext(
                    $session->tenant, $session->activation, $session->userId,
                    $session->user, $scope['permissions'],
                );
                $results = [];
                foreach ($events as $event) {
                    $key = $event['idempotency_key'];
                    $payload = $event['payload'];
                    if ($releasedWindows && ! ConnectedWindowsWritePolicy::enabled($event['event_type'])) {
                        $results[] = $this->defer($key, ConnectedWindowsWritePolicy::disabledCode($event['event_type']), 'This event requires explicit released Windows acceptance. Keep the original transaction.');

                        continue;
                    }
                    if (in_array($event['event_type'], ['purchase.return.v1', 'purchase.correction.v1', 'purchase.correction.complete.v1'], true)) {
                        $enabled = $desktop
                            ? config('pharmacy.native_desktop_purchase_commands') === true
                                && ($releasedWindows || config('pharmacy.branch_management.desktop_offline_grants') === true)
                            : $releasedMobile && config('pharmacy.branch_management.mobile_extended_transactions') === true
                                && config('pharmacy.branch_management.mobile_offline_grants') === true
                                && config('pharmacy.branch_management.mobile_operations') === true;
                        if (! $enabled || ($payload['scope_revision'] ?? null) !== $revision) {
                            $results[] = $this->defer($key, 'branch_purchase_authority_required', 'Current authorized branch purchasing scope is required.');

                            continue;
                        }
                        $flag = $event['event_type'] === 'purchase.return.v1' ? 'native_purchase_return_v1' : 'native_purchase_correction_v1';
                        if (config('pharmacy.'.$flag) !== true) {
                            $results[] = $this->defer($key, 'purchase_contract_disabled', 'Retain this purchase command until the versioned contract is enabled.');

                            continue;
                        }
                        if ($event['event_type'] === 'purchase.correction.complete.v1') {
                            $results[] = app(MobileBranchCommandService::class)->execute($freshSession, $scope, $event);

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
                    if ($releasedWindows && in_array($event['event_type'], ['mobile.branch.sale.return', 'connected.branch.transfer.request.v1', 'connected.branch.transfer.transition.v1', 'mobile.branch.closing.transition', 'connected.expense.post.v1', 'connected.expense.reverse.v1', 'connected.settings.profile.v1'], true)) {
                        if (($payload['scope_revision'] ?? null) !== $revision) {
                            $results[] = $this->defer($key, 'branch_operation_denied', 'Refresh the current branch scope.');

                            continue;
                        }
                        $results[] = app(MobileBranchCommandService::class)->execute($freshSession, $scope, $event, connectedWindows: true);

                        continue;
                    }
                    if ($event['event_type'] === 'connected.purchase.receive.v1') {
                        if (! $releasedWindows || ($payload['scope_revision'] ?? null) !== $revision) {
                            $results[] = $this->defer($key, 'branch_purchase_authority_required', 'Current connected purchase authority is required.');

                            continue;
                        }
                        $results[] = app(MobileBranchCommandService::class)->execute($freshSession, $scope, $event);

                        continue;
                    }
                    if ($releasedWindows && $event['event_type'] === 'inventory.adjusted'
                        && (! $this->isDesktopScopedAdjustment($event) || ! in_array($payload['protocol'] ?? null, [DesktopBranchInventoryAdjustment::PROTOCOL, DesktopBranchInventoryAdjustment::ONLINE_PROTOCOL], true))) {
                        $results[] = $this->defer($key, 'branch_adjustment_identity_required', 'The exact versioned adjustment protocol is required.');

                        continue;
                    }
                    if ($desktop && $event['event_type'] === 'inventory.adjusted'
                        && config('pharmacy.branch_management.desktop_adjustment_sync') === true) {
                        $online = ($payload['protocol'] ?? null) === DesktopBranchInventoryAdjustment::ONLINE_PROTOCOL;
                        if ($online && ! $releasedWindows) {
                            $results[] = $this->defer($key, 'branch_adjustment_identity_required', 'Online adjustments require released Windows proof.');

                            continue;
                        }
                        $results[] = $this->desktopAdjustments->push($freshSession, $scope, $key, $payload, connectedOnline: $online);

                        continue;
                    }
                    if ($releasedWindows && in_array($event['event_type'], ['mobile.customer.payment', 'mobile.supplier.payment', 'mobile.inventory.write_off', 'mobile.cashier.shift'], true)) {
                        if (($payload['scope_revision'] ?? null) !== $revision) {
                            $results[] = $this->defer($key, 'branch_operation_denied', 'Refresh the current branch scope.');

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
                        if ($desktop || ! $releasedMobile || config('pharmacy.branch_management.mobile_extended_transactions') !== true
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
                    $results[] = $this->pushes->push($freshSession, [$event], strictBranchScope: true, connectedCheckout: $releasedWindows)[0];
                }

                return $results;
            });
        });
    }

    private function isDesktopScopedAdjustment(array $event): bool
    {
        return $event['event_type'] === 'inventory.adjusted'
            && (($event['payload']['protocol'] ?? null) === DesktopBranchInventoryAdjustment::PROTOCOL
                || array_key_exists('server_product_batch_id', $event['payload'])
                || array_key_exists('branch_id', $event['payload']));
    }

    public function saleRecoveryStatus(SyncAccessContext $session, string $key, string $location, ?string $revision): array
    {
        return $this->withinTenant($session, function () use ($session, $key, $location, $revision): array {
            $scope = $this->checkedScope($session, $revision);
            abort_unless(in_array('pos.sell', $scope['permissions'], true)
                && in_array($location, $scope['location_ids'], true), 403);
            $sale = Sale::query()->where('idempotency_key', $key)->first();
            if ($sale === null) {
                return ['status' => 'unposted', 'idempotency_key' => $key];
            }
            abort_unless((string) $sale->created_by === (string) $session->userId
                && (string) $sale->stock_location_id === $location, 409);

            return ['status' => 'existing', 'idempotency_key' => $key];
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

    private function assertStream(array $scope, string $stream, bool $releasedMobile): void
    {
        $extended = $releasedMobile && config('pharmacy.branch_management.mobile_operations') === true;
        if (in_array($stream, ['stock_movements', 'goods_receipts', 'purchase_orders', 'purchase_invoices', 'supplier_payments', 'customer_settlements'], true) && ! $extended) {
            $this->conflict('branch_stream_not_supported', 'This stream requires enabled released mobile operations.');
        }
        $permissions = match ($stream) {
            'branches', 'stock_locations' => [],
            'branch_transfers' => BranchTransferService::PERMISSIONS,
            'medicines', 'inventory' => ['pos.sell', 'inventory.manage', 'medicines.manage', 'purchases.manage'],
            'customers' => ['pos.sell', 'customers.manage'],
            'suppliers' => ['purchases.manage', 'purchases.pay'],
            'sales' => ['pos.sell', 'returns.manage', 'reports.view', 'accounting.manage'],
            'inventory_adjustments' => ['inventory.manage', 'inventory.adjust'],
            'stock_movements' => ['inventory.manage', 'inventory.adjust', 'reports.view'],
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
            'purchase_invoices' => $query->whereHas('goodsReceipt', fn ($receipt) => $receipt
                ->where('status', 'posted')->whereIn('stock_location_id', $scope['location_ids'])
                ->whereColumn('goods_receipts.supplier_id', 'purchase_invoices.supplier_id')),
            'supplier_payments' => $query->whereIn('stock_location_id', $scope['location_ids'])
                ->whereHas('invoice', fn ($invoice) => $invoice
                    ->whereColumn('purchase_invoices.supplier_id', 'supplier_payments.supplier_id')
                    ->whereHas('goodsReceipt', fn ($receipt) => $receipt
                        ->where('status', 'posted')->whereIn('stock_location_id', $scope['location_ids'])
                        ->whereColumn('goods_receipts.supplier_id', 'purchase_invoices.supplier_id')
                        ->whereColumn('goods_receipts.stock_location_id', 'supplier_payments.stock_location_id'))),
            'customer_settlements' => $query->whereHas('sale', fn ($sale) => $sale->whereIn('stock_location_id', $scope['location_ids'])),
            'medicines', 'customers', 'suppliers' => $query,
            default => throw new LogicException('No branch synchronization policy for stream.'),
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

    private function withinSyncTransaction(bool $released, Closure $operation): mixed
    {
        $tenant = DB::connection('tenant');
        if (! $released) {
            return $tenant->transaction($operation);
        }

        // Released mobile or Windows authority owns the exact authorized transaction.
        // The controller throws on a rejected result, rolling back that event.
        // Opening an extra savepoint here invalidates released quota evidence.
        if ($tenant->transactionLevel() !== 1) {
            throw new LogicException('Released synchronization requires the outer tenant transaction.');
        }

        return $operation();
    }

    private function withinTenant(SyncAccessContext $session, callable $callback): mixed
    {
        $previous = tenant();
        if ($previous && (string) $previous->id === (string) $session->tenant->id) {
            return $callback();
        }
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
