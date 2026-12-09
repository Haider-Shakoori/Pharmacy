<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LicenseActivation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\BranchSyncGateway;
use App\Services\Branches\ConnectedWindowsDashboard;
use App\Services\Branches\ConnectedWindowsPosCatalog;
use App\Services\Branches\ConnectedWindowsStockWorkspace;
use App\Services\Branches\ConnectedWindowsWritePolicy;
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

    public function dashboard(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsDashboard $dashboard): JsonResponse
    {
        $input = $request->validate(['branch_id' => ['required', 'ulid']]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $dashboard->read($context, $input['branch_id'], $this->revision($request))));
    }

    public function posCatalog(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsPosCatalog $catalog): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'],
            'stock_location_id' => ['required', 'ulid'],
            'q' => ['required', 'string', 'min:1', 'max:120'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $catalog->read($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), trim($input['q']))));
    }

    public function posCustomers(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsPosCatalog $catalog): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'q' => ['required', 'string', 'min:1', 'max:120'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $catalog->customers($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), trim($input['q']))));
    }

    public function posReceipt(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsPosCatalog $catalog): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'sale_id' => ['required', 'ulid'], 'idempotency_key' => ['required', 'string', 'max:191'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $catalog->receipt($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), $input['sale_id'], $input['idempotency_key'])));
    }

    public function saleReturnSources(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'sale_number' => ['required', 'string', 'max:120'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->saleReturnSources($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), trim($input['sale_number']))));
    }

    public function saleReturnQuote(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'sale_id' => ['required', 'ulid'], 'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.sale_line_id' => ['required', 'ulid', 'distinct:strict'],
            'lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->saleReturnQuote($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), $input['sale_id'], $input['lines'])));
    }

    public function administration(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate(['branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid']]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->administration($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request))));
    }

    public function detailedReport(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'kind' => ['required', 'in:sales,returns,purchases,movements'], 'after' => ['nullable', 'ulid'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->detailedReport($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), $input['from'], $input['to'], $input['kind'], $input['after'] ?? null)));
    }

    public function historicalFinance(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->historicalFinance($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), $input['from'], $input['to'])));
    }

    public function financeWorkspace(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate(['branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid']]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->financeWorkspace($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request))));
    }

    public function transfers(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate(['branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid']]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->transfers($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request))));
    }

    public function settlementChoices(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'kind' => ['required', 'in:supplier,customer'], 'q' => ['required', 'string', 'min:1', 'max:120'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->settlementChoices($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), $input['kind'], trim($input['q']))));
    }

    public function purchaseChoices(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'kind' => ['required', 'in:supplier,medicine'], 'q' => ['required', 'string', 'min:1', 'max:120'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->purchaseChoices($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), $input['kind'], trim($input['q']))));
    }

    public function stockWorkspace(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->read($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), trim($input['q'] ?? ''))));
    }

    public function purchaseReturnSources(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'invoice_id' => ['required', 'ulid'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->returnSources($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), $input['invoice_id'])));
    }

    public function purchaseCorrections(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'invoice_id' => ['nullable', 'ulid', 'prohibits:draft_id'],
            'draft_id' => ['nullable', 'ulid'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->corrections($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), $input['invoice_id'] ?? null, $input['draft_id'] ?? null)));
    }

    public function correctionMedicines(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'stock_location_id' => ['required', 'ulid'],
            'draft_id' => ['required', 'ulid'], 'q' => ['required', 'string', 'min:1', 'max:120'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->correctionMedicines($context, $input['branch_id'],
                $input['stock_location_id'], $this->revision($request), $input['draft_id'], trim($input['q']))));
    }

    public function purchaseReturnPreview(Request $request, StandaloneDeviceActivationService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'], 'location_id' => ['required', 'ulid'],
            'order_id' => ['required', 'ulid'], 'invoice_id' => ['required', 'ulid'], 'supplier_id' => ['required', 'ulid'],
            'receipt_line_id' => ['required', 'ulid'], 'batch_id' => ['required', 'ulid'],
            'quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'landed_cost_treatment' => ['required', 'in:refundable,non_refundable'],
        ]);

        return $this->response($this->authorized($request, $access,
            fn (MobileAccessContext $context): array => $workspace->previewReturn($context, $input['branch_id'], $this->revision($request), $input)));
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

    public function pushChallenge(Request $request, StandaloneDeviceActivationService $access): JsonResponse
    {
        abort_unless(config('license_standalone_activation.connected_windows_sync_enabled') === true
            && ConnectedWindowsWritePolicy::anyEnabled(), 404);
        $input = $request->validate(['body_sha256' => ['required', 'string', 'regex:/\\A[0-9a-f]{64}\\z/']]);
        $token = $this->token($request);

        return $this->response($access->connectedPushChallenge($token, $this->revision($request), $input['body_sha256']));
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
        $provenWrite = collect($input['events'])->contains(fn (array $event): bool => ConnectedWindowsWritePolicy::enabled($event['event_type']));
        if ($provenWrite && count($input['events']) !== 1) {
            abort(422, 'A device-proven Windows push requires exactly one event.');
        }
        foreach ($input['events'] as $event) {
            try {
                $results[] = $this->authorized($request, $access, function (MobileAccessContext $context) use ($request, $sync, $event): array {
                    $revision = $this->revision($request);
                    if (isset(ConnectedWindowsWritePolicy::FLAGS[$event['event_type']]) && ! ConnectedWindowsWritePolicy::enabled($event['event_type'])) {
                        throw new RejectedReleasedSyncEvent([
                            'idempotency_key' => $event['idempotency_key'],
                            'status' => 'rejected',
                            'code' => ConnectedWindowsWritePolicy::disabledCode($event['event_type']),
                            'message' => 'Keep the original transaction until connected Windows writes are authorized.',
                            'retryable' => true,
                            'requires_reconciliation' => true,
                        ]);
                    }
                    $result = $sync->push($context, [$event], $revision, desktop: true, releasedWindows: true)[0];
                    if (($result['status'] ?? null) !== 'accepted') {
                        throw new RejectedReleasedSyncEvent($result);
                    }

                    return $result;
                }, $provenWrite);
            } catch (RejectedReleasedSyncEvent $exception) {
                $results[] = $exception->result;
            }
        }

        return $this->response(['results' => $results]);
    }

    private function authorized(Request $request, StandaloneDeviceActivationService $access, Closure $operation, bool $provePush = false): mixed
    {
        abort_unless(config('license_standalone_activation.connected_windows_sync_enabled') === true, 404);
        $token = $this->token($request);
        $callback = function (Tenant $tenant, LicenseActivation $activation, User $user) use ($operation): mixed {
            $permissions = $user->roles->flatMap(fn ($role) => $role->permissions->pluck('code'))->unique()->sort()->values()->all();
            $snapshot = [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
                'roles' => $user->roles->pluck('code')->unique()->sort()->values()->all(),
                'permissions' => $permissions,
            ];

            return $operation(new MobileAccessContext($tenant, $activation, (int) $user->id, $snapshot, $permissions));
        };
        if (! $provePush) {
            return $access->withConnectedOperationalSession($token, $callback);
        }
        $challenge = $request->header('X-Darmaltoon-Operation-Challenge');
        $encoded = $request->header('X-Darmaltoon-Operation-Signature');
        if (! is_string($challenge) || $challenge === '' || strlen($challenge) > 8192
            || ! is_string($encoded) || strlen($encoded) > 100) {
            throw new AuthenticationException('A device proof is required for connected Windows writes.');
        }
        $signature = base64_decode($encoded, true);
        if ($signature === false || base64_encode($signature) !== $encoded || strlen($signature) > 72) {
            throw new AuthenticationException('Invalid device proof.');
        }

        return $access->withProvenConnectedPush($token, $this->revision($request), hash('sha256', $request->getContent()), $challenge, $signature, $callback);
    }

    private function token(Request $request): string
    {
        $token = $request->bearerToken();
        if (! is_string($token) || $token === '') {
            throw new AuthenticationException('A connected Windows session is required.');
        }

        return $token;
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
