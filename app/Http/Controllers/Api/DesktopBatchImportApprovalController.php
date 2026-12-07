<?php

namespace App\Http\Controllers\Api;

use App\Enums\LicenseStatus;
use App\Models\Business;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\Subscription;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\DesktopBatchImportApprovals;
use App\Services\Desktop\DesktopAccessService;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Subscriptions\SubscriptionHealthService;
use App\Services\Sync\SyncAccessContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class DesktopBatchImportApprovalController
{
    public function __construct(
        private DesktopAccessService $desktop,
        private SignedTokenVerifier $tokens,
        private SubscriptionHealthService $health,
        private BranchScopeService $branches,
        private DesktopBatchImportApprovals $approvals,
    ) {}

    public function store(Request $request, string $branch): JsonResponse
    {
        $this->enabled();
        $input = $request->validate([
            'confirmation' => ['required', 'in:approve_exact_batch_mapping'],
            'request_key' => ['required', 'uuid'],
            'database_instance_id' => ['required', 'uuid', 'not_in:00000000-0000-0000-0000-000000000000', 'lowercase'],
            'local_batch_id' => ['required', 'string', 'max:36', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'local_medicine_id' => ['required', 'string', 'max:36', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'server_batch_id' => ['required', 'ulid'],
            'server_medicine_id' => ['required', 'ulid'],
            'stock_location_id' => ['required', 'ulid'],
            'remote_payload_json' => ['required', 'string', 'json', 'max:8192'],
            'batch_content_json' => ['required', 'string', 'json', 'max:8192'],
            'cursor_before' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            return $this->run($request, $branch, fn (SyncAccessContext $session, array $scope, int $expires): array =>
                $this->approvals->approve($session, $scope, $branch, $input, $expires));
        } catch (UniqueConstraintViolationException) {
            abort(409, 'The exact batch mapping already has an approval. Retry the original request.');
        }
    }

    public function show(Request $request, string $branch, string $approval): JsonResponse
    {
        return $this->run($request, $branch, fn (SyncAccessContext $session, array $scope, int $expires): array =>
            $this->approvals->current($session, $scope, $branch, $approval, $expires));
    }

    public function revoke(Request $request, string $branch, string $approval): JsonResponse
    {
        return $this->run($request, $branch, fn (SyncAccessContext $session): array =>
            $this->approvals->revoke($branch, $approval, $session->userId), requireInventory: false);
    }

    private function run(Request $request, string $branch, Closure $command, bool $requireInventory = true): JsonResponse
    {
        $this->enabled();
        $session = $this->desktop->authenticate($request);
        $claims = $this->tokens->verify((string) $request->bearerToken(), purpose: 'desktop_access');

        return DB::connection('central')->transaction(function () use ($request, $branch, $command, $requireInventory, $session, $claims): JsonResponse {
            // Match the licensing lock order; revocation cannot race token issuance.
            $tenant = (string) $session->tenant->id;
            $business = Business::query()->where('tenant_id', $tenant)->lockForUpdate()->first();
            $subscription = $business === null ? null : Subscription::query()->where('business_id', $business->id)
                ->whereKey($session->activation->license->subscription_id)->lockForUpdate()->first();
            $license = $subscription === null ? null : License::query()->where('subscription_id', $subscription->id)
                ->lockForUpdate()->find($session->activation->license_id);
            $activation = $license === null ? null : LicenseActivation::query()->where('license_id', $license->id)
                ->whereNull('revoked_at')->lockForUpdate()->find($session->activation->id);
            abort_unless($business !== null && (bool) ($business->desktop_cloud_sync_enabled ?? true)
                && $subscription !== null && $this->health->forSubscription($subscription)->isOperational()
                && $license?->status === LicenseStatus::Active && $license->revoked_at === null
                && $activation !== null && $activation->platform === 'windows' && $activation->device_id === $claims['device_id']
                && $claims['tenant_id'] === $tenant && (int) $claims['user_id'] === $session->userId
                && (int) $activation->current_user_id === $session->userId
                && (int) $activation->session_version === (int) ($claims['session_version'] ?? 0)
                && $activation->session_issued_at?->getTimestamp() === (int) $claims['issued_at']
                && $activation->session_expires_at?->isFuture(), 403);
            $expires = min((int) $claims['expires_at'], $activation->session_expires_at->getTimestamp());

            return $session->tenant->run(fn (): JsonResponse => DB::connection('tenant')->transaction(
                function () use ($request, $branch, $command, $requireInventory, $session, $expires): JsonResponse {
                    $current = function () use ($request, $branch, $requireInventory, $session, $expires): array {
                        $scope = $this->branches->forUser($session->userId);
                        $revision = $request->header('X-Darmaltoon-Branch-Scope');
                        abort_unless(is_string($revision) && hash_equals($scope['revision'], $revision)
                            && $scope['mode'] === 'all' && in_array('users.manage', $scope['permissions'], true)
                            && in_array($branch, $scope['branch_ids'], true)
                            && (! $requireInventory || in_array('inventory.adjust', $scope['permissions'], true))
                            && now()->getTimestamp() < $expires, 403);

                        return $scope;
                    };
                    $result = $command($session, $current(), $expires);
                    $current();

                    return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
                },
            ));
        });
    }

    private function enabled(): void
    {
        abort_unless(config('pharmacy.branch_management.desktop_batch_import_approvals') === true, 404);
    }
}
