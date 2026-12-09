<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\ConnectedWindowsPosCatalog;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Mobile\OnlineMobileCheckout;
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
