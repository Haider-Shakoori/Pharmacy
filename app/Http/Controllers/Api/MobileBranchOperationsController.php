<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchStockTransfer;
use App\Services\Branches\BranchFinancialReport;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\BranchTransferService;
use App\Services\Mobile\MobileAccessService;
use App\Services\Mobile\MobileAccessContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MobileBranchOperationsController extends Controller
{
    public function __construct(
        private readonly MobileAccessService $access,
        private readonly BranchScopeService $scopes,
        private readonly BranchFinancialReport $reports,
        private readonly BranchTransferService $transfers,
    ) {}

    public function finances(Request $request, string $branch): JsonResponse
    {
        $input = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        abort_if(CarbonImmutable::parse($input['from'])->diffInDays(CarbonImmutable::parse($input['to'])) > 366, 422);

        return $this->run($request, $branch, 'reports.view', function (MobileAccessContext $context, array $scope) use ($input, $branch): array {
            $report = $this->reports->report($context->userId, $input['from'], $input['to'], $branch, $scope['selected']);

            return ['from' => $input['from'], 'to' => $input['to'], 'rows' => $report['rows'], 'total' => $report['total']];
        });
    }

    public function store(Request $request, string $branch): JsonResponse
    {
        $input = $request->validate([
            'action_key' => ['required', 'string', 'max:100'],
            'source_location_id' => ['required', 'ulid'],
            'destination_location_id' => ['required', 'ulid'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
        ]);

        return $this->run($request, $branch, 'transfers.request', function (MobileAccessContext $context, array $scope) use ($input): array {
            abort_unless(in_array($input['source_location_id'], $scope['selected'], true)
                && in_array($input['destination_location_id'], $scope['all'], true), 403);
            $transfer = $this->transfers->request($context->userId, $input, $input['action_key']);

            return ['id' => $transfer->id, 'status' => $transfer->status];
        });
    }

    public function transition(Request $request, string $branch, string $transfer, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['approve', 'cancel', 'dispatch', 'receive'], true), 404);
        $input = $request->validate(['action_key' => ['required', 'string', 'max:100'], 'lines' => ['sometimes', 'array', 'max:100']]);

        return $this->run($request, $branch, 'transfers.'.($action === 'cancel' ? 'approve' : $action),
            function (MobileAccessContext $context, array $scope) use ($input, $transfer, $action): array {
                $row = BranchStockTransfer::query()
                    ->whereIn($action === 'receive' ? 'destination_location_id' : 'source_location_id', $scope['selected'])
                    ->lockForUpdate()->findOrFail($transfer);
                $result = $this->transfers->transition($context->userId, (string) $row->id, $action, $input['action_key'], $input['lines'] ?? []);

                return ['id' => $result->id, 'status' => $result->status];
            });
    }

    private function run(Request $request, string $branch, string $permission, Closure $operation): JsonResponse
    {
        abort_unless(config('pharmacy.branch_management.mobile_operations') === true, 404);
        abort_unless($this->access->usesReleasedProtocol($request), 403);
        $result = $this->access->mutate($request, function (MobileAccessContext $context) use ($request, $branch, $permission, $operation): array {
            // Released session authority holds the tenant and central locks.
            $authorized = function () use ($request, $branch, $permission, $context): array {
                $scope = $this->scopes->forUser($context->userId);
                $revision = $request->header('X-Darmaltoon-Branch-Scope');
                abort_unless(is_string($revision) && hash_equals($scope['revision'], $revision)
                    && in_array($branch, $scope['branch_ids'], true)
                    && in_array($permission, $scope['permissions'], true), 403);
                $selected = collect($scope['locations'])->whereStrict('branch_id', $branch)->pluck('id')->all();
                abort_if($selected === [], 403);

                return ['selected' => $selected, 'all' => $scope['location_ids'], 'revision' => $revision];
            };
            $scope = $authorized();
            $data = $operation($context, $scope);
            $authorized();

            return ['branch_id' => $branch, 'scope_revision' => $scope['revision'], ...$data];
        });

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }
}
