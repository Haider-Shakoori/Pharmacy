<?php

namespace App\Http\Controllers\Api;

use App\Models\BranchStockTransfer;
use App\Services\Branches\BranchFinancialReport;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\BranchTransferService;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Mobile\MobileAccessService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class MobileBranchWorkspaceController
{
    public function __construct(
        private MobileAccessService $access,
        private BranchScopeService $scopes,
        private BranchTransferService $transfers,
        private BranchFinancialReport $reports,
    ) {}

    public function finances(Request $request, string $branch): JsonResponse
    {
        $input = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        abort_if(CarbonImmutable::parse($input['from'])->diffInDays(CarbonImmutable::parse($input['to'])) > 366, 422);

        return $this->run($request, $branch, 'reports.view', function (MobileAccessContext $session, array $scope) use ($branch, $input): array {
            $report = $this->reports->report($session->userId, $input['from'], $input['to'], $branch, $scope['selected']);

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

        return $this->run($request, $branch, 'transfers.request', function (MobileAccessContext $session, array $scope) use ($input): array {
            abort_unless(in_array($input['source_location_id'], $scope['selected'], true)
                && in_array($input['destination_location_id'], $scope['all'], true), 403);
            $transfer = $this->transfers->request($session->userId, $input, $input['action_key']);

            return ['id' => $transfer->id, 'status' => $transfer->status];
        }, true);
    }

    public function transition(Request $request, string $branch, string $transfer, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['approve', 'cancel', 'dispatch', 'receive'], true), 404);
        $input = $request->validate([
            'action_key' => ['required', 'string', 'max:100'],
            'lines' => ['sometimes', 'array', 'max:100'],
        ]);

        return $this->run($request, $branch, 'transfers.'.($action === 'cancel' ? 'approve' : $action),
            function (MobileAccessContext $session, array $scope) use ($transfer, $action, $input): array {
                $row = BranchStockTransfer::query()
                    ->whereIn($action === 'receive' ? 'destination_location_id' : 'source_location_id', $scope['selected'])
                    ->lockForUpdate()->findOrFail($transfer);
                $row = $this->transfers->transition($session->userId, (string) $row->id, $action, $input['action_key'], $input['lines'] ?? []);

                return ['id' => $row->id, 'status' => $row->status];
            }, true);
    }

    private function run(Request $request, string $branch, string $permission, Closure $operation, bool $write = false): JsonResponse
    {
        abort_unless(config('pharmacy.branch_management.mobile_offline_grants') === true
            && config('pharmacy.branch_management.mobile_workspace') === true
            && (! $write || config('pharmacy.branch_management.mobile_transfer_commands') === true), 404);
        abort_unless($this->access->usesReleasedProtocol($request), 403);

        // Only the released session authority can execute this callback. Its
        // tenant and central locks remain held until the operation returns.
        return $this->access->mutate($request, function (MobileAccessContext $session) use ($request, $branch, $permission, $operation): JsonResponse {
            $authorize = function () use ($request, $branch, $permission, $session): array {
                $scope = $this->scopes->forUser($session->userId);
                $revision = $request->header('X-Darmaltoon-Branch-Scope');
                abort_unless(is_string($revision) && hash_equals($scope['revision'], $revision)
                    && in_array($branch, $scope['branch_ids'], true) && in_array($permission, $scope['permissions'], true), 403);
                $selected = collect($scope['locations'])->whereStrict('branch_id', $branch)->pluck('id')->all();
                abort_if($selected === [], 403);

                return ['revision' => $scope['revision'], 'selected' => $selected, 'all' => $scope['location_ids']];
            };
            $scope = $authorize();
            $result = $operation($session, $scope);
            $authorize();

            return response()->json(['data' => [...$result, 'branch_id' => $branch, 'scope_revision' => $scope['revision']]])
                ->header('Cache-Control', 'private, no-store');
        });
    }
}
