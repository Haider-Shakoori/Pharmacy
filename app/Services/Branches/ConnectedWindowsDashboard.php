<?php

namespace App\Services\Branches;

use App\Models\ProductBatch;
use App\Models\Sale;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Mobile\MobileAccessContext;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Read-only online dashboard. Never read outside the explicitly selected branch. */
final class ConnectedWindowsDashboard
{
    public function __construct(private readonly BranchScopeService $scopes, private readonly DailyClosingService $closing) {}

    public function read(MobileAccessContext $session, string $branch, string $revision): array
    {
        $scope = $this->scopes->forUser($session->userId);
        if (! hash_equals($scope['revision'], $revision)) {
            $this->deny('branch_scope_changed');
        }
        if (! in_array($branch, $scope['branch_ids'], true)) {
            $this->deny('branch_location_denied');
        }

        $locations = collect($scope['locations'])->where('branch_id', $branch)->pluck('id')->all();
        $date = $this->closing->businessDate();
        $inventory = null;
        $sales = null;
        if (array_intersect(['pos.sell', 'inventory.manage', 'medicines.manage', 'purchases.manage'], $scope['permissions']) !== []) {
            $batches = ProductBatch::query()->where('branch_id', $branch)
                ->whereIn('stock_location_id', $locations)->where('available_quantity', '>', 0);
            $inventory = [
                'stocked_batches' => (clone $batches)->count(),
                'expired_batches' => (clone $batches)->whereDate('expires_at', '<', $date)->count(),
            ];
        }
        if (array_intersect(['pos.sell', 'returns.manage', 'reports.view', 'accounting.manage'], $scope['permissions']) !== []) {
            $sales = [
                'completed_today' => Sale::query()->whereIn('stock_location_id', $locations)
                    ->whereDate('business_date', $date)->where('status', 'completed')->count(),
            ];
        }

        return [
            'schema_version' => 1,
            'tenant_id' => $scope['tenant_id'],
            'user_id' => $scope['user_id'],
            'branch_id' => $branch,
            'scope_revision' => $revision,
            'business_date' => $date,
            'cashier_shifts_enabled' => $this->closing->shiftsEnabled(),
            'inventory' => $inventory,
            'sales' => $sales,
        ];
    }

    private function deny(string $code): never
    {
        throw new HttpResponseException(response()->json([
            'code' => $code,
            'message' => 'Current assigned branch access is required.',
        ], 409));
    }
}
