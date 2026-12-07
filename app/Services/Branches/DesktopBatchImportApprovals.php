<?php

namespace App\Services\Branches;

use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Services\Inventory\InventoryBatchSnapshot;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Sync\SyncAccessContext;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Explicit administrator decisions, never natural-key or legacy-cache matching. */
final class DesktopBatchImportApprovals
{
    public function __construct(private readonly OfflineLeaseSigner $signer) {}

    public function approve(SyncAccessContext $session, array $scope, string $branch, array $input, int $sessionExpires): array
    {
        $input['cursor_before'] ??= null;
        $this->snapshot($scope, $branch, $input);
        $digest = hash('sha256', json_encode([$session->userId, (string) $session->activation->id,
            (string) $session->activation->device_id, $branch, $input], JSON_THROW_ON_ERROR));
        $table = DB::connection('tenant')->table('desktop_batch_import_approvals');
        $row = (clone $table)->where('request_key', $input['request_key'])->lockForUpdate()->first();
        if ($row !== null) {
            abort_unless(hash_equals($row->request_sha256, $digest) && $row->revoked_at === null, 409);
        } else {
            abort_if((clone $table)->where('database_instance_id', $input['database_instance_id'])
                ->where(fn ($query) => $query->where('local_batch_id', $input['local_batch_id'])
                    ->orWhere('server_batch_id', $input['server_batch_id']))->exists(), 409);
            $id = (string) Str::ulid();
            $table->insert([
                'id' => $id, 'request_key' => $input['request_key'],
                'database_instance_id' => $input['database_instance_id'], 'local_batch_id' => $input['local_batch_id'],
                'server_batch_id' => $input['server_batch_id'], 'branch_id' => $branch,
                'stock_location_id' => $input['stock_location_id'], 'user_id' => $session->userId,
                'activation_id' => (string) $session->activation->id, 'device_id' => (string) $session->activation->device_id,
                'request_sha256' => $digest, 'approved_facts' => json_encode($input, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            $row = (clone $table)->where('id', $id)->first();
        }

        return $this->issue($session, $scope, $row, $sessionExpires);
    }

    public function current(SyncAccessContext $session, array $scope, string $branch, string $id, int $sessionExpires): array
    {
        $row = DB::connection('tenant')->table('desktop_batch_import_approvals')
            ->where('id', $id)->where('branch_id', $branch)->lockForUpdate()->first();
        abort_unless($row !== null, 404);

        return $this->issue($session, $scope, $row, $sessionExpires);
    }

    public function revoke(string $branch, string $id, int $actor): array
    {
        $table = DB::connection('tenant')->table('desktop_batch_import_approvals');
        $row = (clone $table)->where('id', $id)->where('branch_id', $branch)->lockForUpdate()->first();
        abort_unless($row !== null, 404);
        if ($row->revoked_at === null) {
            (clone $table)->where('id', $id)->update(['revoked_at' => now(), 'revoked_by' => $actor]);
        }

        return ['source_record' => $id, 'revoked' => true];
    }

    private function issue(SyncAccessContext $session, array $scope, object $row, int $sessionExpires): array
    {
        abort_unless($row->revoked_at === null && (int) $row->user_id === $session->userId
            && $row->activation_id === (string) $session->activation->id
            && $row->device_id === (string) $session->activation->device_id, 403);
        $input = json_decode($row->approved_facts, true, flags: JSON_THROW_ON_ERROR);
        $this->snapshot($scope, $row->branch_id, $input, validateContents: false);
        $issued = now()->startOfSecond()->toImmutable();
        $expires = min($issued->getTimestamp() + 300, $sessionExpires);
        abort_unless($expires > $issued->getTimestamp(), 403);
        $token = $this->signer->sign([
            'Protocol' => 'desktop_scoped_batch_approval_v1', 'SourceRecord' => $row->id,
            'UserId' => (string) $session->userId, 'ActivationId' => $row->activation_id,
            'DeviceId' => $row->device_id, 'ScopeRevision' => $scope['revision'],
            'IssuedAt' => $issued->toISOString(), 'ExpiresAt' => CarbonImmutable::createFromTimestampUTC($expires)->toISOString(),
            'Ticket' => [
                'Mapping' => [
                    'Local' => ['TenantId' => (string) $session->tenant->id, 'DatabaseInstanceId' => $row->database_instance_id,
                        'BranchId' => $row->branch_id, 'StockLocationId' => $row->stock_location_id, 'LocalBatchId' => $row->local_batch_id],
                    'ServerProductBatchId' => $row->server_batch_id, 'ReconciliationReference' => $row->id,
                ],
                'Evidence' => ['Kind' => 2, 'BackendIdentityReference' => $row->server_batch_id, 'LocalAuditReference' => $row->id],
                'ServerMedicineId' => $input['server_medicine_id'], 'LocalMedicineId' => $input['local_medicine_id'],
                'RemoteJsonSha256' => strtoupper(hash('sha256', $input['remote_payload_json'])), 'CursorBefore' => $input['cursor_before'],
            ],
            'BatchContentSha256' => strtoupper(hash('sha256', $input['batch_content_json'])),
        ]);
        $history = DB::connection('tenant')->table('desktop_batch_import_approval_issuances');
        $tokenDigest = hash('sha256', $token);
        if (! (clone $history)->where('token_sha256', $tokenDigest)->exists()) {
            $history->insert(['approval_id' => $row->id, 'token_sha256' => $tokenDigest, 'signed_token' => $token, 'created_at' => now()]);
        }

        return [
            'protocol' => 'desktop_batch_approval_response_v1', 'source_record' => $row->id,
            'tenant_id' => (string) $session->tenant->id, 'user_id' => (string) $session->userId,
            'activation_id' => $row->activation_id, 'device_id' => $row->device_id,
            'database_instance_id' => $row->database_instance_id, 'branch_id' => $row->branch_id,
            'stock_location_id' => $row->stock_location_id, 'server_batch_id' => $row->server_batch_id,
            'scope_revision' => $scope['revision'], 'approval_token' => $token,
        ];
    }

    private function snapshot(array $scope, string $branch, array $input, bool $validateContents = true): void
    {
        $location = $input['stock_location_id'];
        abort_unless(in_array($branch, $scope['branch_ids'], true) && in_array($location, $scope['location_ids'], true), 403);
        abort_unless(StockLocation::query()->whereKey($location)->where('branch_id', $branch)
            ->where('is_active', true)->lockForUpdate()->exists(), 403);
        $batch = ProductBatch::query()->whereKey($input['server_batch_id'])->where('branch_id', $branch)
            ->where('stock_location_id', $location)->lockForUpdate()->first();
        abort_unless($batch !== null && $batch->id === $input['server_batch_id']
            && $batch->medicine_id === $input['server_medicine_id'], 409);
        // Current reads authorize the historical approval, not a replacement snapshot.
        // Exact linkage must remain available after an interrupted adjustment changes
        // server stock. The importer independently rechecks the approved remote bytes.
        if (! $validateContents) {
            return;
        }
        $remote = InventoryBatchSnapshot::forBatch($batch);
        // The importer cannot yet reconcile these related identities. Do not approve
        // a lossy import that would silently drop purchasing or movement provenance.
        foreach (['supplier_id', 'purchase_order_id', 'goods_receipt_id', 'last_movement_at'] as $field) {
            abort_unless($remote[$field] === null, 409);
        }
        $proposed = json_decode($input['remote_payload_json'], true, flags: JSON_THROW_ON_ERROR);
        abort_unless(is_array($proposed), 422);
        ksort($remote);
        ksort($proposed);
        abort_unless($remote === $proposed, 409);
        $local = json_decode($input['batch_content_json'], true, flags: JSON_THROW_ON_ERROR);
        $expected = [
            'Id' => $input['local_batch_id'], 'MedicineId' => $input['local_medicine_id'],
            'SupplierId' => null, 'PurchaseOrderId' => null, 'GoodsReceiptId' => null,
            'BranchId' => $branch, 'StockLocationId' => $location,
            'BatchNumber' => $remote['batch_number'] === '' ? null : $remote['batch_number'], 'BatchKey' => $remote['batch_key'],
            'ManufacturedAt' => $remote['manufactured_at'], 'ExpiresAt' => $remote['expires_at'],
            'Status' => $remote['status'], 'LastMovementAt' => null,
        ];
        abort_unless(is_array($local) && count($local) === count($expected) + 6, 422);
        foreach ($expected as $key => $value) {
            abort_unless(array_key_exists($key, $local) && $local[$key] === $value, 409);
        }
        foreach (['ReceivedQuantity' => 'received_quantity', 'AvailableQuantity' => 'available_quantity',
            'PurchaseCost' => 'purchase_cost', 'SalePrice' => 'sale_price'] as $key => $field) {
            abort_unless(array_key_exists($key, $local), 422);
            if ($remote[$field] === null) {
                abort_unless($local[$key] === null, 409);
            } else {
                abort_unless((is_int($local[$key]) || is_float($local[$key]))
                    && preg_match('/\A[0-9]{1,9}(?:\.[0-9]{1,4})?\z/', (string) $local[$key]) === 1
                    && BigDecimal::of((string) $local[$key])->isEqualTo($remote[$field]), 409);
            }
        }
        foreach (['CreatedAt' => 'server_created_at', 'UpdatedAt' => 'server_updated_at'] as $key => $field) {
            abort_unless(isset($local[$key]) && is_string($local[$key])
                && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(?:Z|\+00:00)\z/', $local[$key]) === 1, 422);
            abort_unless(CarbonImmutable::parse($local[$key])->equalTo(CarbonImmutable::parse($remote[$field])), 409);
        }
    }
}
