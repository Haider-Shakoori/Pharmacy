<?php

namespace App\Services\Branches;

use App\Models\Customer;
use App\Models\Medicine;
use App\Services\Settings\PharmacySettings;
use App\Services\Mobile\MobileAccessContext;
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

    public function read(MobileAccessContext $session, string $branch, string $location, string $revision, string $search): array
    {
        $scope = $this->scope($session, $branch, $location, $revision);
        $eligible = static fn ($query) => $query->where('branch_id', $branch)
            ->where('stock_location_id', $location)->where('status', 'active')
            ->where('available_quantity', '>', 0)->whereNotNull('sale_price')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()));
        $items = Medicine::query()->where('is_active', true)->where('prescription_required', false)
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
            'checkout_protocol' => 'connected_checkout_v1',
            'has_more' => $items->count() > 50,
            'items' => $items->take(50)->map(fn (Medicine $medicine) => [
                'id' => $medicine->id, 'code' => $medicine->medicine_code, 'name' => $medicine->brand_name,
                'sale_unit' => $medicine->sale_unit, 'available' => (string) $medicine->available,
                'price_min' => (string) $medicine->price_min, 'price_max' => (string) $medicine->price_max,
            ])->values()->all(),
        ];
    }
}
