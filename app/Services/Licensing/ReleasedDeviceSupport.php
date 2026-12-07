<?php

namespace App\Services\Licensing;

use App\Models\LicenseActivation;
use App\Models\LicenseSupportAction;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Explicitly scoped, audited revocation. Offline leases are not
 * retroactively erased; the old allocation remains reserved. */
final readonly class ReleasedDeviceSupport
{
    public function __construct(private LicenseMutationLock $locks) {}

    public function revoke(Subscription $subscription, string $activationId, PlatformAdmin $actor, string $reason): void
    {
        $db = DB::connection('central');
        $db->transaction(function () use ($subscription, $activationId, $actor, $reason, $db): void {
            $current = $this->locks->subscription($db, (string) $subscription->id);
            $license = $current->license()->lockForUpdate()->firstOrFail();
            $admin = PlatformAdmin::query()->lockForUpdate()->find($actor->id);
            if ($admin === null || ! $admin->is_active || config('license_security.write_enabled') !== true
                || config('entitlement_admin.enabled') !== true
                || ! in_array((string) $admin->id, (array) config('license_security.write_admin_ids', []), true)) {
                throw new AuthorizationException('Device support access is required.');
            }
            if (! in_array($reason, ['device_lost', 'hardware_replacement', 'security_incident', 'customer_request'], true)) {
                throw ValidationException::withMessages(['reason' => 'Select an approved device support reason.']);
            }
            $activation = LicenseActivation::query()->where('license_id', $license->id)->lockForUpdate()->findOrFail($activationId);
            if ($activation->revoked_at !== null) {
                return; // Repeat requests cannot issue new grants or overwrite history.
            }
            $activation->forceFill([
                'revoked_at' => now(),
                'session_version' => max(1, (int) $activation->session_version + 1),
                'current_user_id' => null, 'current_user_name' => null, 'current_user_email' => null,
                'session_issued_at' => null, 'session_expires_at' => null, 'last_session_activity_at' => null,
            ])->save();
            LicenseSupportAction::query()->create([
                'license_id' => $license->id, 'license_activation_id' => $activation->id,
                'platform_admin_id' => $admin->id, 'action' => 'released_device_revoked',
                'metadata' => ['reason_code' => $reason, 'platform' => $activation->platform],
            ]);
        });
    }
}
