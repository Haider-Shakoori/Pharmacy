<?php

namespace App\Http\Controllers\Api;

use App\Enums\LicenseStatus;
use App\Models\BranchStockTransfer;
use App\Models\Business;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\Subscription;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\BranchTransferService;
use App\Services\Desktop\DesktopAccessService;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Subscriptions\SubscriptionHealthService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class DesktopBranchTransferCommandController
{
    public function __construct(
        private DesktopAccessService $desktop,
        private SignedTokenVerifier $tokens,
        private SubscriptionHealthService $health,
        private BranchScopeService $branches,
        private BranchTransferService $transfers,
    ) {}

    public function store(Request $request, string $branch): JsonResponse
    {
        $this->enabled();
        $input = $request->validate([
            'action_key' => ['required', 'string', 'max:100'],
            'source_location_id' => ['required', 'ulid'],
            'destination_location_id' => ['required', 'ulid'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
        ]);

        return $this->run($request, $branch, 'transfers.request', function (int $actor, array $scope) use ($input): BranchStockTransfer {
            abort_unless(in_array($input['source_location_id'], $scope['selected'], true)
                && in_array($input['destination_location_id'], $scope['all'], true), 403);

            return $this->transfers->request($actor, $input, $input['action_key']);
        });
    }

    public function transition(Request $request, string $branch, string $transfer, string $action): JsonResponse
    {
        $this->enabled();
        $input = $request->validate([
            'action_key' => ['required', 'string', 'max:100'],
            'lines' => ['sometimes', 'array', 'max:100'],
        ]);
        $permission = $action === 'cancel' ? 'approve' : $action;

        return $this->run($request, $branch, 'transfers.'.$permission, function (int $actor, array $scope) use ($input, $transfer, $action): BranchStockTransfer {
            $row = BranchStockTransfer::query()
                ->whereIn($action === 'receive' ? 'destination_location_id' : 'source_location_id', $scope['selected'])
                ->lockForUpdate()->findOrFail($transfer);

            return $this->transfers->transition($actor, (string) $row->id, $action, $input['action_key'], $input['lines'] ?? []);
        });
    }

    private function run(Request $request, string $branch, string $permission, Closure $command): JsonResponse
    {
        $session = $this->desktop->authenticate($request);
        $claims = $this->tokens->verify((string) $request->bearerToken(), purpose: 'desktop_access');

        return DB::connection('central')->transaction(function () use ($request, $branch, $permission, $command, $session, $claims): JsonResponse {
            // Keep the same lock order as licensing mutations.
            $tenantId = (string) $session->tenant->id;
            $business = Business::query()->where('tenant_id', $tenantId)->lockForUpdate()->first();
            $subscription = $business === null ? null : Subscription::query()->where('business_id', $business->id)
                ->whereKey($session->activation->license->subscription_id)->lockForUpdate()->first();
            $license = $subscription === null ? null : License::query()->where('subscription_id', $subscription->id)
                ->lockForUpdate()->find($session->activation->license_id);
            $current = $license === null ? null : LicenseActivation::query()->where('license_id', $license->id)
                ->whereNull('revoked_at')->lockForUpdate()->find($session->activation->id);
            abort_unless($business !== null && (bool) ($business->desktop_cloud_sync_enabled ?? true)
                && $subscription !== null && $this->health->forSubscription($subscription)->isOperational()
                && $license?->status === LicenseStatus::Active && $license->revoked_at === null
                && $current !== null && $current->platform === 'windows' && $current->device_id === $claims['device_id']
                && $claims['tenant_id'] === $tenantId && (int) $claims['user_id'] === $session->userId
                && (int) $current->current_user_id === $session->userId
                && (int) $current->session_version === (int) ($claims['session_version'] ?? 0)
                && $current->session_issued_at?->getTimestamp() === (int) $claims['issued_at'], 403);

            return $session->tenant->run(fn (): JsonResponse => DB::connection('tenant')->transaction(
                function () use ($request, $branch, $permission, $command, $session, $claims): JsonResponse {
                    $authorized = function () use ($request, $branch, $permission, $session, $claims): array {
                        $scope = $this->branches->forUser($session->userId);
                        $revision = $request->header('X-Darmaltoon-Branch-Scope');
                        abort_unless(is_string($revision) && hash_equals($scope['revision'], $revision)
                            && in_array($branch, $scope['branch_ids'], true) && in_array($permission, $scope['permissions'], true)
                            && now()->getTimestamp() < (int) $claims['expires_at'], 403);

                        return [
                            'selected' => collect($scope['locations'])->whereStrict('branch_id', $branch)->pluck('id')->all(),
                            'all' => $scope['location_ids'],
                        ];
                    };
                    $transfer = $command($session->userId, $authorized());
                    $authorized();

                    return response()->json(['data' => ['id' => $transfer->id, 'status' => $transfer->status]])
                        ->header('Cache-Control', 'private, no-store');
                },
            ));
        });
    }

    private function enabled(): void
    {
        abort_unless(config('pharmacy.branch_management.desktop_transfer_commands') === true, 404);
    }
}
