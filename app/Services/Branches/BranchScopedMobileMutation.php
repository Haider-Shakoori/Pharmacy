<?php

namespace App\Services\Branches;

use App\Models\CashierShift;
use App\Models\GoodsReceipt;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Services\Sync\SyncAccessContext;

/**
 * Authorize only exact, persisted branch references. A client-selected
 * location never assigns an unowned purchase order or invoice to a branch.
 * Must run inside the current released session's tenant transaction.
 */
final class BranchScopedMobileMutation
{
    public function rejection(SyncAccessContext $session, array $scope, array $event): ?string
    {
        $type = $event['event_type'];
        $payload = $event['payload'];
        $permissions = match ($type) {
            'mobile.inventory.write_off' => ['inventory.adjust'],
            'mobile.cashier.shift' => ['daily_closing.perform'],
            'mobile.customer.payment' => ['customers.manage', 'pos.sell'],
            'mobile.supplier.payment' => ['purchases.manage', 'purchases.pay'],
            'mobile.supplier.credit_note', 'purchase.return.v1', 'purchase.correction.v1' => ['inventory.adjust', 'purchases.manage', 'accounting.manage'],
            default => null,
        };
        if ($permissions === null) {
            return 'branch_event_not_supported';
        }
        if (array_diff($permissions, $scope['permissions']) !== []) {
            return 'branch_permission_denied';
        }
        if (($payload['idempotency_key'] ?? null) !== $event['idempotency_key']
            || ($payload['actor_id'] ?? null) !== (string) $session->userId) {
            return 'branch_identity_mismatch';
        }
        $location = $payload[in_array($type, ['mobile.supplier.credit_note', 'purchase.return.v1', 'purchase.correction.v1'], true) ? 'location_id' : 'stock_location_id'] ?? null;
        if (! is_string($location) || ! in_array($location, $scope['location_ids'], true)) {
            return 'branch_location_denied';
        }
        $stock = StockLocation::query()->where('is_active', true)->lockForUpdate()->find($location);
        if ($stock === null || ! in_array($stock->branch_id, $scope['branch_ids'], true)) {
            return 'branch_location_denied';
        }

        if ($type === 'mobile.cashier.shift') {
            if (($payload['operation'] ?? null) === 'close') {
                $shift = CashierShift::query()->where('stock_location_id', $location)
                    ->where('user_id', $session->userId)->lockForUpdate()->find($payload['shift_id'] ?? '');

                return $shift !== null ? null : 'branch_reference_denied';
            }

            return in_array($payload['operation'] ?? null, ['open', 'finalize'], true)
                ? null : 'branch_event_not_supported';
        }

        if ($type === 'mobile.inventory.write_off') {
            $batch = $this->batch($payload, $stock);

            return $batch !== null ? null : 'branch_reference_denied';
        }

        $invoiceId = $payload['invoice_id'] ?? null;
        if (! is_string($invoiceId) || $invoiceId === '') {
            return 'branch_reference_denied';
        }

        if ($type === 'mobile.customer.payment') {
            $sale = Sale::query()->where('stock_location_id', $location)->where('status', 'completed')
                ->lockForUpdate()->find($invoiceId);

            return $sale !== null && (string) $sale->customer_id === ($payload['party_id'] ?? null)
                ? null : 'branch_reference_denied';
        }

        $party = $payload[in_array($type, ['mobile.supplier.credit_note', 'purchase.return.v1', 'purchase.correction.v1'], true) ? 'supplier_id' : 'party_id'] ?? null;
        $invoice = PurchaseInvoice::query()->lockForUpdate()->find($invoiceId);
        if ($invoice === null || ! is_string($party) || (string) $invoice->supplier_id !== $party
            || $invoice->goods_receipt_id === null) {
            return 'branch_reference_denied';
        }
        $receipt = GoodsReceipt::query()->where('stock_location_id', $location)
            ->where('supplier_id', $party)->lockForUpdate()->find($invoice->goods_receipt_id);
        if ($receipt === null || ($receipt->status !== 'posted' && $type !== 'purchase.correction.v1')) {
            return 'branch_reference_denied';
        }
        if ($type === 'purchase.correction.v1') {
            // The correction service locks and checks every receipt and batch.
            return null;
        }
        if (in_array($type, ['mobile.supplier.credit_note', 'purchase.return.v1'], true)) {
            $batch = $this->batch($payload, $stock);
            if ($batch === null || (string) $batch->goods_receipt_id !== (string) $receipt->id
                || (string) $batch->supplier_id !== $party) {
                return 'branch_reference_denied';
            }
        }

        return null;
    }

    private function batch(array $payload, StockLocation $stock): ?ProductBatch
    {
        $id = $payload['batch_id'] ?? null;
        if (! is_string($id) || $id === '') {
            return null;
        }

        return ProductBatch::query()->where('stock_location_id', $stock->id)
            ->where('branch_id', $stock->branch_id)->lockForUpdate()->find($id);
    }
}
