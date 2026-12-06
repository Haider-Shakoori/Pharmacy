<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\Branches\BranchFinancialReport;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\BranchTransferService;
use App\Services\Desktop\DesktopAccessService;
use App\Services\Sync\SyncAccessContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DesktopBranchReadController extends Controller
{
    public function finances(Request $request, string $branch, DesktopAccessService $access, BranchScopeService $scopes, BranchFinancialReport $reports): JsonResponse
    {
        $session = $this->session($request, $access);
        $input = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        abort_if(CarbonImmutable::parse($input['from'])->diffInDays(CarbonImmutable::parse($input['to'])) > 366, 422);

        $result = $session->tenant->run(fn (): array => DB::connection('tenant')->transaction(
            function () use ($request, $branch, $session, $scopes, $reports, $input): array {
                $scope = $this->current($request, $session, $branch, $scopes);
                abort_unless(in_array('reports.view', $scope['permissions'], true), 403);
                $report = $reports->report($session->userId, $input['from'], $input['to'], $branch, $scope['location_ids']);

                return [
                    'branch_id' => $branch, 'scope_revision' => $scope['revision'], 'from' => $input['from'], 'to' => $input['to'],
                    'rows' => $report['rows'], 'total' => $report['total'],
                ];
            },
        ));

        return $this->response($result);
    }

    public function transfers(Request $request, string $branch, DesktopAccessService $access, BranchScopeService $scopes,
        BranchTransferService $transfers): JsonResponse
    {
        $session = $this->session($request, $access);
        $result = $session->tenant->run(fn (): array => DB::connection('tenant')->transaction(
            function () use ($request, $branch, $session, $scopes, $transfers): array {
                $scope = $this->current($request, $session, $branch, $scopes);
                abort_if(array_intersect(BranchTransferService::PERMISSIONS, $scope['permissions']) === [], 403);
                $user = User::query()->where('is_active', true)->findOrFail($session->userId);
                $locations = StockLocation::query()->where('branch_id', $branch)->where('is_active', true)
                    ->whereIn('id', $scope['location_ids'])->pluck('id');
                $rows = $transfers->visible($user)
                    ->where(fn ($query) => $query->whereIn('source_location_id', $locations)->orWhereIn('destination_location_id', $locations))
                    ->latest('created_at')->orderByDesc('id')->limit(100)
                    ->get(['id', 'source_location_id', 'destination_location_id', 'status', 'created_at']);

                return [
                    'branch_id' => $branch, 'scope_revision' => $scope['revision'],
                    'rows' => $rows->map(static fn ($transfer): array => [
                        'id' => $transfer->id,
                        'side' => $locations->containsStrict($transfer->source_location_id) ? 'outbound' : 'inbound',
                        'status' => $transfer->status,
                        'created_at' => $transfer->created_at?->toIso8601String(),
                    ])->all(),
                ];
            },
        ));

        return $this->response($result);
    }

    public function transfer(Request $request, string $branch, string $transfer, DesktopAccessService $access,
        BranchScopeService $scopes, BranchTransferService $transfers): JsonResponse
    {
        $session = $this->session($request, $access);
        $result = $session->tenant->run(fn (): array => DB::connection('tenant')->transaction(
            function () use ($request, $branch, $transfer, $session, $scopes, $transfers): array {
                $scope = $this->current($request, $session, $branch, $scopes);
                abort_if(array_intersect(BranchTransferService::PERMISSIONS, $scope['permissions']) === [], 403);
                $user = User::query()->where('is_active', true)->findOrFail($session->userId);
                $locations = StockLocation::query()->where('branch_id', $branch)->where('is_active', true)
                    ->whereIn('id', $scope['location_ids'])->pluck('id');
                $row = $transfers->visible($user)->whereKey($transfer)
                    ->where(fn ($query) => $query->whereIn('source_location_id', $locations)->orWhereIn('destination_location_id', $locations))
                    ->firstOrFail();
                $lines = $row->lines()->with('sourceBatch.medicine')->orderBy('id')->limit(101)->get();
                abort_if($lines->count() > 100, 409);

                return [
                    'id' => $row->id,
                    'branch_id' => $branch,
                    'scope_revision' => $scope['revision'],
                    'side' => $locations->containsStrict($row->source_location_id) ? 'outbound' : 'inbound',
                    'status' => $row->status,
                    'lines' => $lines->map(static fn ($line): array => [
                        'id' => $line->id,
                        'medicine_name' => $line->sourceBatch?->stock_location_id === $row->source_location_id
                            ? $line->sourceBatch?->medicine?->brand_name : null,
                        'quantity' => $line->quantity,
                        'received_quantity' => $line->received_quantity,
                    ])->all(),
                ];
            },
        ));

        return $this->response($result);
    }

    public function batchIdentity(Request $request, string $branch, string $location, string $batch,
        DesktopAccessService $access, BranchScopeService $scopes): JsonResponse
    {
        abort_unless(config('pharmacy.branch_management.desktop_adjustment_sync') === true, 404);
        $session = $this->session($request, $access);
        $result = $session->tenant->run(fn (): array => DB::connection('tenant')->transaction(
            function () use ($request, $branch, $location, $batch, $session, $scopes): array {
                $scope = $this->current($request, $session, $branch, $scopes);
                abort_unless(in_array('inventory.adjust', $scope['permissions'], true), 403);
                abort_unless(in_array($location, $scope['location_ids'], true), 404);
                $locationRow = StockLocation::query()->whereKey($location)->where('branch_id', $branch)
                    ->where('is_active', true)->first(['id']);
                abort_unless($locationRow !== null && $locationRow->id === $location, 404);
                $identity = ProductBatch::query()->whereKey($batch)->where('branch_id', $branch)
                    ->where('stock_location_id', $location)->first(['id']);
                abort_unless($identity !== null && $identity->id === $batch, 404);

                return [
                    'protocol' => 'desktop_branch_batch_identity_v1',
                    'scope_revision' => $scope['revision'],
                    'branch_id' => $branch,
                    'stock_location_id' => $location,
                    'id' => $identity->id,
                ];
            },
        ));

        return $this->response($result);
    }

    private function session(Request $request, DesktopAccessService $access): SyncAccessContext
    {
        abort_unless(config('pharmacy.branch_management.desktop_read_models') === true, 404);
        $session = $access->authenticate($request);
        abort_unless((bool) ($session->tenant->business?->desktop_cloud_sync_enabled ?? true), 403);

        return $session;
    }

    private function current(Request $request, SyncAccessContext $session, string $branch, BranchScopeService $scopes): array
    {
        $scope = $scopes->forUser($session->userId);
        $revision = $request->header('X-Darmaltoon-Branch-Scope');
        abort_unless(is_string($revision) && hash_equals($scope['revision'], $revision)
            && in_array($branch, $scope['branch_ids'], true), 403);

        return $scope;
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
