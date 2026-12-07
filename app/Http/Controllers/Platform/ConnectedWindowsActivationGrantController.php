<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Licensing\CentralDeviceQuotaUnavailable;
use App\Services\Licensing\ConnectedWindowsActivationGrant;
use App\Services\Licensing\DevicePublicKey;
use App\Services\Licensing\HostedReleasedLicenseAuthority;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

final class ConnectedWindowsActivationGrantController extends Controller
{
    public function __invoke(Request $request, Subscription $subscription,
        HostedReleasedLicenseAuthority $authority, ConnectedWindowsActivationGrant $grants): JsonResponse|Response
    {
        abort_unless(ConnectedWindowsActivationGrant::enabled()
            && config('entitlement_admin.enabled') === true && config('license_security.write_enabled') === true, 404);
        $actor = $request->user('platform');
        abort_unless($actor instanceof PlatformAdmin && $actor->is_active
            && in_array((string) $actor->id, (array) config('license_security.write_admin_ids', []), true), 403);
        $input = $request->validate([
            'device_id' => ['required', 'uuid'],
            'key_algorithm' => ['required', 'in:ecdsa-p256-sha256,ed25519'],
            'public_key' => ['required', 'string', 'max:1024'],
            'confirm' => ['required', 'accepted'],
        ]);
        try {
            $key = DevicePublicKey::fromTransport($input['key_algorithm'], $input['public_key']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['public_key' => 'The device public key is invalid.']);
        }
        $tenant = $subscription->business?->tenant;
        $license = $subscription->license;
        abort_unless($tenant instanceof Tenant && $license !== null, 404);
        try {
            $data = $tenant->run(fn () => $authority->withCurrent(
                (string) $tenant->id, (string) $subscription->id, (string) $license->id, $license->version,
                fn ($active, $quotas, $subject, $central) => $grants->issue(
                    $central, $active, $quotas, $subject, strtolower($input['device_id']), $key, $actor,
                ),
            ));
        } catch (AuthenticationException|CentralDeviceQuotaUnavailable|LogicException) {
            abort(409, 'The connected Windows key could not be issued.');
        }

        if (! $request->expectsJson()) {
            return response()->view('platform.licenses.standalone-key', [
                'subscription' => $subscription, 'key' => $data['activation_key'],
                'connected' => true, 'expires' => $data['expires_at'],
            ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }

        return response()->json(['data' => $data])
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
