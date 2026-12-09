<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LicenseActivation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\BranchSyncGateway;
use App\Services\Licensing\StandaloneDeviceActivationService;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Mobile\RejectedReleasedSyncEvent;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ConnectedWindowsSyncController extends Controller
{
    public function scope(Request $request, StandaloneDeviceActivationService $access, BranchScopeService $scopes): JsonResponse
    {
        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $scopes->forUser($context->userId)));
    }

    public function status(Request $request, StandaloneDeviceActivationService $access): JsonResponse
    {
        return $this->response($this->authorized($request, $access, fn (): array => [
            'enabled' => true,
            'managed_by' => 'platform',
            'message' => 'Branch-scoped connected Windows synchronization is enabled.',
        ]));
    }

    public function pull(Request $request, string $stream, StandaloneDeviceActivationService $access, BranchSyncGateway $sync): JsonResponse
    {
        $max = (int) config('pharmacy.performance.sync_max_page_size', 250);
        $input = $request->validate([
            'cursor' => ['nullable', 'string', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.$max],
        ]);

        return $this->response($this->authorized($request, $access, fn (MobileAccessContext $context): array => $sync->pull(
            $context, $stream, $input['cursor'] ?? null,
            (int) ($input['limit'] ?? config('pharmacy.performance.sync_page_size', 100)), $this->revision($request), releasedWindows: true,
        )));
    }

    public function push(Request $request, StandaloneDeviceActivationService $access, BranchSyncGateway $sync): JsonResponse
    {
        $input = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:25'],
            'events.*.idempotency_key' => ['required', 'string', 'max:191', 'distinct:strict'],
            'events.*.event_type' => ['required', 'string', 'max:100'],
            'events.*.payload' => ['required', 'array'],
        ]);
        $results = [];
        foreach ($input['events'] as $event) {
            try {
                $results[] = $this->authorized($request, $access, function (MobileAccessContext $context) use ($request, $sync, $event): array {
                    $revision = $this->revision($request);
                    if ($event['event_type'] === 'sale.completed' && config('license_standalone_activation.connected_windows_sale_write_enabled') !== true) {
                        throw new RejectedReleasedSyncEvent([
                            'idempotency_key' => $event['idempotency_key'],
                            'status' => 'rejected',
                            'code' => 'windows_sale_write_disabled',
                            'message' => 'Keep the original sale until connected Windows writes are authorized.',
                            'retryable' => true,
                            'requires_reconciliation' => true,
                        ]);
                    }
                    $result = $sync->push($context, [$event], $revision, desktop: true, releasedWindows: true)[0];
                    if (($result['status'] ?? null) !== 'accepted') {
                        throw new RejectedReleasedSyncEvent($result);
                    }

                    return $result;
                });
            } catch (RejectedReleasedSyncEvent $exception) {
                $results[] = $exception->result;
            }
        }

        return $this->response(['results' => $results]);
    }

    private function authorized(Request $request, StandaloneDeviceActivationService $access, Closure $operation): mixed
    {
        abort_unless(config('license_standalone_activation.connected_windows_sync_enabled') === true, 404);
        $token = $request->bearerToken();
        if (! is_string($token) || $token === '') {
            throw new AuthenticationException('A connected Windows session is required.');
        }

        return $access->withConnectedOperationalSession($token, function (Tenant $tenant, LicenseActivation $activation, User $user) use ($operation): mixed {
            $permissions = $user->roles->flatMap(fn ($role) => $role->permissions->pluck('code'))->unique()->sort()->values()->all();
            $snapshot = [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
                'roles' => $user->roles->pluck('code')->unique()->sort()->values()->all(),
                'permissions' => $permissions,
            ];

            return $operation(new MobileAccessContext($tenant, $activation, (int) $user->id, $snapshot, $permissions));
        });
    }

    private function revision(Request $request): string
    {
        $revision = $request->header('X-Darmaltoon-Branch-Scope');
        if (! is_string($revision) || preg_match('/\A[0-9a-f]{64}\z/', $revision) !== 1) {
            throw new HttpResponseException(response()->json([
                'code' => 'branch_protocol_required',
                'message' => 'A current branch scope revision is required. Retain pending transactions.',
            ], 409));
        }

        return $revision;
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['data' => $data, 'server_time' => now()->toIso8601String()])
            ->header('Cache-Control', 'no-store, private');
    }
}
