<?php

namespace App\Services\Branches;

use App\Models\Customer;
use App\Models\Medicine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\User;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Sales\WebPrescriptionReview;
use App\Services\Settings\PharmacySettings;
use Illuminate\Http\Exceptions\HttpResponseException;

final class ConnectedWindowsPosCatalog
{
    public function __construct(private readonly BranchScopeService $scopes) {}

    private function scope(MobileAccessContext $session, string $branch, string $location, string $revision): array
    {
        $scope = $this->scopes->forUser($session->userId);
        if (! hash_equals($scope['revision'], $revision)) {
            throw new HttpResponseException(response()->json(['code' => 'branch_scope_changed'], 409));
        }
        abort_unless(in_array('pos.sell', $scope['permissions'], true), 403);
        abort_unless(in_array($branch, $scope['branch_ids'], true)
            && collect($scope['locations'])->contains(fn ($item) => $item['id'] === $location && $item['branch_id'] === $branch), 403);

        return $scope;
    }

    public function customers(MobileAccessContext $session, string $branch, string $location, string $revision, string $search): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        abort_unless(trim($search) !== '', 422);
        $customers = Customer::query()->where('is_active', true)
            ->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('phone', $search))
            ->orderBy('name')->orderBy('id')->limit(51)->get(['id', 'name', 'phone']);

        return [
            'schema_version' => 1, 'tenant_id' => $scope['tenant_id'], 'user_id' => $scope['user_id'],
            'branch_id' => $branch, 'stock_location_id' => $location, 'scope_revision' => $revision,
            'credit_enabled' => app(PharmacySettings::class)->sales($session->tenant)['allow_credit_sales'],
            'has_more' => $customers->count() > 50,
            'customers' => $customers->take(50)->map(fn (Customer $customer) => [
                'id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone,
            ])->values()->all(),
        ];
    }

    public function receipt(MobileAccessContext $session, string $branch, string $location, string $revision, string $saleId, string $key): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        $sale = Sale::query()->whereKey($saleId)->where('stock_location_id', $location)
            ->where('created_by', $session->userId)->where('status', 'completed')->where('currency', 'AFN')
            ->where('idempotency_key', $key)->with('customer:id,name')->firstOrFail();
        $lines = $sale->lines()->orderBy('id')->limit(51)->get();
        abort_unless($lines->count() > 0 && $lines->count() <= 50, 409);

        return [
            'schema_version' => 1, 'tenant_id' => $scope['tenant_id'], 'user_id' => $scope['user_id'],
            'branch_id' => $branch, 'stock_location_id' => $location, 'scope_revision' => $revision,
            'sale_id' => $sale->id, 'idempotency_key' => $sale->idempotency_key,
            'sale_number' => $sale->sale_number, 'business_date' => $sale->business_date->toDateString(),
            'customer_name' => $sale->customer?->name, 'currency' => $sale->currency,
            'total' => $sale->grand_total, 'paid' => $sale->paid_total, 'due' => $sale->due_total,
            'lines' => $lines->map(fn (SaleLine $line) => [
                'description' => $line->description, 'quantity' => $line->quantity,
                'unit_price' => $line->unit_price, 'line_total' => $line->line_total,
            ])->values()->all(),
        ];
    }

    public function read(MobileAccessContext $session, string $branch, string $location, string $revision, string $search): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        $eligible = static fn ($query) => $query->where('branch_id', $branch)
            ->where('stock_location_id', $location)->where('status', 'active')
            ->where('available_quantity', '>', 0)->whereNotNull('sale_price')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()));
        $canReview = WebPrescriptionReview::canReview(User::query()->findOrFail($session->userId));
        $items = Medicine::query()->where('is_active', true)
            ->when(! $canReview, fn ($query) => $query->where('prescription_required', false))
            ->where(fn ($query) => $query->where('barcode', $search)
                ->orWhere('medicine_code', 'like', '%'.$search.'%')
                ->orWhere('brand_name', 'like', '%'.$search.'%'))
            ->whereHas('batches', $eligible)
            ->withSum(['batches as available' => $eligible], 'available_quantity')
            ->withMin(['batches as price_min' => $eligible], 'sale_price')
            ->withMax(['batches as price_max' => $eligible], 'sale_price')
            ->orderBy('brand_name')->orderBy('id')->limit(51)->get();

        return [
            'schema_version' => 1, 'tenant_id' => $scope['tenant_id'], 'user_id' => $scope['user_id'],
            'branch_id' => $branch, 'stock_location_id' => $location, 'scope_revision' => $revision,
            'checkout_protocol' => 'connected_checkout_v2',
            'prescription_review_allowed' => $canReview,
            'has_more' => $items->count() > 50,
            'items' => $items->take(50)->map(fn (Medicine $medicine) => [
                'id' => $medicine->id, 'code' => $medicine->medicine_code, 'name' => $medicine->brand_name,
                'sale_unit' => $medicine->sale_unit, 'available' => (string) $medicine->available,
                'prescription_required' => (bool) $medicine->prescription_required,
                'price_min' => (string) $medicine->price_min, 'price_max' => (string) $medicine->price_max,
            ])->values()->all(),
        ];
    }
}
