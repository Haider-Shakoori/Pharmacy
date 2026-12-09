<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\ConnectedWindowsDashboard;
use App\Services\Branches\ConnectedWindowsPosCatalog;
use App\Services\Branches\ConnectedWindowsStockWorkspace;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Mobile\OnlineMobileCheckout;
use App\Services\Mobile\OnlineMobileCommands;
use App\Services\Mobile\ReleasedMobileAccessService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OnlineMobileController extends Controller
{
    public function scope(Request $request, ReleasedMobileAccessService $access, BranchScopeService $scopes): JsonResponse
    {
        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $scopes->forUser($context->userId));
    }

    public function catalog(Request $request, ReleasedMobileAccessService $access, ConnectedWindowsPosCatalog $catalog): JsonResponse
    {
        $input = $this->searchInput($request);

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $catalog->read(
            $context, $input['branch_id'], $input['stock_location_id'], $this->revision($request), trim($input['q'])));
    }

    public function customers(Request $request, ReleasedMobileAccessService $access, ConnectedWindowsPosCatalog $catalog): JsonResponse
    {
        $input = $this->searchInput($request);

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $catalog->customers(
            $context, $input['branch_id'], $input['stock_location_id'], $this->revision($request), trim($input['q'])));
    }

    public function checkout(Request $request, ReleasedMobileAccessService $access, OnlineMobileCheckout $checkout): JsonResponse
    {
        abort_unless(config('license_released_mobile.online_checkout_enabled') === true, 404);
        $input = OnlineMobileCheckout::validated($request->all());

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $checkout->submit(
            $context, $this->revision($request), $input));
    }

    public function recover(Request $request, ReleasedMobileAccessService $access, OnlineMobileCheckout $checkout): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'],
            'stock_location_id' => ['required', 'ulid'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $checkout->recover(
            $context, $this->revision($request), $input['branch_id'], $input['stock_location_id'], $input['idempotency_key']));
    }

    public function dashboard(Request $request, ReleasedMobileAccessService $access, ConnectedWindowsDashboard $dashboard): JsonResponse
    {
        $input = $request->validate(['branch_id' => ['required', 'ulid']]);

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $dashboard->read($context, $input['branch_id'], $this->revision($request)));
    }

    public function workspace(Request $request, string $kind, ReleasedMobileAccessService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        abort_unless(in_array($kind, ['stock', 'finance', 'transfers'], true), 404);
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'],
            'stock_location_id' => ['required', 'ulid'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->authorized($request, $access, function (MobileAccessContext $context) use ($request, $kind, $input, $workspace): array {
            $branch = $input['branch_id'];
            $location = $input['stock_location_id'];
            $revision = $this->revision($request);
            $result = match ($kind) {
                'stock' => $workspace->read($context, $branch, $location, $revision, trim($input['q'] ?? '')),
                'finance' => $workspace->financeWorkspace($context, $branch, $location, $revision),
                'transfers' => $workspace->transfers($context, $branch, $location, $revision),
            };

            // Shared projections include desktop write capability hints. Do not
            // advertise those capabilities to mobile until its write APIs exist.
            foreach (array_keys($result) as $field) {
                if (str_starts_with($field, 'can_') || str_ends_with($field, '_enabled')) {
                    if (is_bool($result[$field])) {
                        $result[$field] = false;
                    }
                }
            }
            if ($kind === 'transfers') {
                $result['destinations'] = [];
                $result['items'] = array_map(static function (array $row): array {
                    unset($row['actions']);

                    return $row;
                }, $result['items']);
            }
            $result['read_only'] = true;

            return $result;
        });
    }

    public function report(Request $request, ReleasedMobileAccessService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'],
            'stock_location_id' => ['required', 'ulid'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'kind' => ['required', 'in:sales,returns,purchases,movements'],
            'after' => ['nullable', 'ulid'],
        ]);

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $workspace->detailedReport(
            $context, $input['branch_id'], $input['stock_location_id'], $this->revision($request),
            $input['from'], $input['to'], $input['kind'], $input['after'] ?? null));
    }

    public function historicalFinance(Request $request, ReleasedMobileAccessService $access, ConnectedWindowsStockWorkspace $workspace): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'],
            'stock_location_id' => ['required', 'ulid'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $workspace->historicalFinance(
            $context, $input['branch_id'], $input['stock_location_id'], $this->revision($request), $input['from'], $input['to']));
    }

    public function cancel(Request $request, ReleasedMobileAccessService $access, OnlineMobileCheckout $checkout): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'ulid'],
            'stock_location_id' => ['required', 'ulid'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $checkout->cancel(
            $context, $this->revision($request), $input['branch_id'], $input['stock_location_id'], $input['idempotency_key']));
    }

    public function command(Request $request, ReleasedMobileAccessService $access, OnlineMobileCommands $commands): JsonResponse
    {
        abort_unless(config('license_released_mobile.online_commands_enabled') === true, 404);
        $input = OnlineMobileCommands::validated($request->all());

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $commands->submit($context, $this->revision($request), $input));
    }

    public function commandReceipt(Request $request, ReleasedMobileAccessService $access, OnlineMobileCommands $commands): JsonResponse
    {
        $input = OnlineMobileCommands::validated($request->all());

        return $this->authorized($request, $access, fn (MobileAccessContext $context): array => $commands->recover($context, $this->revision($request), $input));
    }

    private function searchInput(Request $request): array
    {
        return $request->validate([
            'branch_id' => ['required', 'ulid'],
            'stock_location_id' => ['required', 'ulid'],
            'q' => ['required', 'string', 'min:1', 'max:120'],
        ]);
    }

    private function revision(Request $request): string
    {
        $revision = $request->header('X-Darmaltoon-Branch-Scope');
        if (! is_string($revision) || preg_match('/\A[0-9a-f]{64}\z/', $revision) !== 1) {
            throw new HttpResponseException(response()->json(['code' => 'branch_protocol_required'], 409));
        }

        return $revision;
    }

    private function authorized(Request $request, ReleasedMobileAccessService $access, Closure $operation): JsonResponse
    {
        abort_unless(config('license_released_mobile.online_only_enabled') === true, 404);
        $token = $request->bearerToken();
        if (! is_string($token) || $token === '') {
            throw new AuthenticationException('An online-only mobile session is required.');
        }

        return response()->json([
            'data' => $access->online($token, $operation),
            'server_time' => now()->toIso8601String(),
        ])->header('Cache-Control', 'no-store, private');
    }
}
