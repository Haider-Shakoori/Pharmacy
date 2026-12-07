<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\LicenseActivation;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Services\Licensing\ReleasedDeviceSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ReleasedDeviceSupportController extends Controller
{
    public function revoke(Request $request, Subscription $subscription, LicenseActivation $activation,
        ReleasedDeviceSupport $support): JsonResponse|RedirectResponse
    {
        abort_unless(config('entitlement_admin.enabled') === true && config('license_security.write_enabled') === true, 404);
        $actor = $request->user('platform');
        abort_unless($actor instanceof PlatformAdmin && $actor->is_active
            && in_array((string) $actor->id, (array) config('license_security.write_admin_ids', []), true), 403);
        $input = $request->validate([
            'confirm' => ['required', 'accepted'],
            'reason' => ['required', 'in:device_lost,hardware_replacement,security_incident,customer_request'],
        ]);
        $support->revoke($subscription, (string) $activation->id, $actor, $input['reason']);

        if (! $request->expectsJson()) {
            return redirect()->route('platform.licenses.show', $subscription)
                ->with('success', __('license_security.revocation_saved'))
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['data' => ['revoked' => true, 'offline_capacity_retained' => true]])
            ->header('Cache-Control', 'private, no-store');
    }
}
