<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Licensing\CentralDeviceQuotaUnavailable;
use App\Services\Licensing\HostedReleasedLicenseAuthority;
use App\Services\Licensing\StandaloneInstallationAllocation;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class StandaloneAllocationController extends Controller
{
    public function __invoke(Request $request, Subscription $subscription,
        HostedReleasedLicenseAuthority $authority, StandaloneInstallationAllocation $allocations): JsonResponse|Response
    {
        abort_unless(config('entitlement_admin.enabled') === true && config('license_security.write_enabled') === true, 404);
        $admin = $request->user('platform');
        abort_unless($admin instanceof PlatformAdmin && $admin->is_active
            && in_array((string) $admin->id, (array) config('license_security.write_admin_ids', []), true), 403);
        $input = $request->validate([
            'device_id' => ['required', 'uuid'],
            'max_active_users' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'max_branches' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'max_lan_terminals' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'confirm' => ['required', 'accepted'],
        ]);
        $tenant = $subscription->business?->tenant;
        $license = $subscription->license;
        abort_unless($tenant instanceof Tenant && $license !== null, 404);

        try {
            $data = $tenant->run(fn () => $authority->withCurrent(
                (string) $tenant->id, (string) $subscription->id, (string) $license->id, $license->version,
                fn ($active, $quotas, $subject, $central) => $allocations->issueKey(
                    $central, $active, strtolower($input['device_id']), (int) $input['max_active_users'],
                    (int) $input['max_branches'], (int) $input['max_lan_terminals'], $admin,
                ),
            ));
        } catch (AuthenticationException|\LogicException|\InvalidArgumentException|CentralDeviceQuotaUnavailable) {
            abort(409, 'The installation allocation is not available. No reservation was changed.');
        }

        return $this->keyResponse($request, $subscription, $data);
    }

    public function show(Request $request, Subscription $subscription): Response
    {
        $this->authorized($request);
        $rows = DB::connection('central')->table(StandaloneInstallationAllocation::TABLE)
            ->where('subscription_id', $subscription->id)->orderBy('reserved_at_epoch')
            ->get(['id', 'device_id', 'max_active_users', 'max_branches', 'max_lan_terminals',
                'activation_id', 'consumed_at_epoch']);
        $license = $subscription->license;
        $devices = $license === null ? collect() : $license->activations()->where('platform', 'windows')
            ->get(['id', 'device_id', 'revoked_at'])->keyBy('device_id');

        return response()->view('platform.licenses.standalone-allocations', compact('subscription', 'rows', 'devices'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function replace(Request $request, Subscription $subscription,
        HostedReleasedLicenseAuthority $authority, StandaloneInstallationAllocation $allocations): JsonResponse|Response
    {
        $actor = $this->authorized($request);
        $input = $request->validate([
            'allocation_id' => ['required', 'ulid'], 'device_id' => ['required', 'uuid'],
            'reason' => ['required', 'in:device_lost,hardware_replacement,security_incident'],
            'confirm' => ['required', 'accepted'], 'backup_acknowledged' => ['required', 'accepted'],
        ]);
        $tenant = $subscription->business?->tenant;
        $license = $subscription->license;
        abort_unless($tenant instanceof Tenant && $license !== null, 404);
        try {
            $data = $tenant->run(fn () => $authority->withCurrent(
                (string) $tenant->id, (string) $subscription->id, (string) $license->id, $license->version,
                fn ($active, $quotas, $subject, $central) => $allocations->replace(
                    $central, $active, $input['allocation_id'], strtolower($input['device_id']), $actor, $input['reason'],
                ),
            ));
        } catch (AuthenticationException|\LogicException|\InvalidArgumentException|CentralDeviceQuotaUnavailable) {
            abort(409, 'Replacement is unavailable. The original device must be revoked for at least seven days. No reservation was transferred.');
        }

        return $this->keyResponse($request, $subscription, $data);
    }

    private function authorized(Request $request): PlatformAdmin
    {
        abort_unless(config('entitlement_admin.enabled') === true && config('license_security.write_enabled') === true, 404);
        $admin = $request->user('platform');
        abort_unless($admin instanceof PlatformAdmin && $admin->is_active
            && in_array((string) $admin->id, (array) config('license_security.write_admin_ids', []), true), 403);

        return $admin;
    }

    private function keyResponse(Request $request, Subscription $subscription, array $data): JsonResponse|Response
    {
        if ($request->expectsJson()) {
            return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
        }

        // Never flash plaintext activation keys into the session or persist
        // them in the database. Display directly once in a non-cacheable page.
        return response()->view('platform.licenses.standalone-key', [
            'subscription' => $subscription, 'key' => $data['activation_key'],
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
