<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Licensing\HostedReleasedLicenseAuthority;
use App\Services\Licensing\StandaloneInstallationAllocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StandaloneAllocationController extends Controller
{
    public function __invoke(Request $request, Subscription $subscription,
        HostedReleasedLicenseAuthority $authority, StandaloneInstallationAllocation $allocations): JsonResponse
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
        } catch (\Illuminate\Auth\AuthenticationException|\LogicException|\InvalidArgumentException|\App\Services\Licensing\CentralDeviceQuotaUnavailable) {
            abort(409, 'The installation allocation is not available. No reservation was changed.');
        }

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
