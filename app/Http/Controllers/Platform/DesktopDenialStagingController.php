<?php

namespace App\Http\Controllers\Platform;

use App\Services\Licensing\DesktopDenialAuthorityRehearsal;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use App\Support\Licensing\DesktopRecoveryStaging;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Throwable;

final class DesktopDenialStagingController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function __invoke(Request $request): JsonResponse
    {
        if (! DesktopRecoveryStaging::denialEnabled() || ! $request->isSecure()
            || $request->getHost() !== DesktopRecoveryStaging::HOST
            || ! DesktopRecoveryStaging::hasIsolatedResolvedConnection()) {
            return $this->failure(404);
        }
        if (! RateLimiter::attempt('staging-desktop-denial:'.hash('sha256', (string) $request->ip()), 20, static fn () => true)) {
            return $this->failure(429);
        }
        if (! $request->isJson() || $request->query->all() !== [] || strlen($request->getContent()) > 2048) {
            return $this->failure(422);
        }

        $lease = $request->bearerToken();
        $device = $request->json('device_id');
        $fingerprint = config('desktop_recovery_staging.denial_lease_sha256');
        if (! is_string($lease) || strlen($lease) > 8192 || ! hash_equals($fingerprint, hash('sha256', $lease))
            || ! is_string($device) || preg_match('/\A[!-~]{1,128}\z/', $device) !== 1) {
            return $this->failure(401);
        }

        try {
            $claims = app(SignedTokenVerifier::class)->verify($lease, purpose: 'offline_lease', allowExpired: true);
            if (($claims['tenant_id'] ?? null) !== config('desktop_recovery_staging.tenant_id')
                || ($claims['activation_id'] ?? null) !== config('desktop_recovery_staging.activation_id')
                || ($claims['device_id'] ?? null) !== $device) {
                return $this->failure(401);
            }
            $clock = now()->toImmutable();
            $denial = app(DesktopDenialAuthorityRehearsal::class)->record($lease, $device, $clock, stableEnvelope: true);
            if ($denial === null) {
                return $this->failure(409);
            }
            // Never silently change the signed bytes for the same authoritative event.
            if ($denial['expires_at'] <= $clock->getTimestamp()) {
                return $this->failure(409);
            }

            return response()->json(['signed_denial' => app(OfflineLeaseSigner::class)->sign($denial)], 403, self::HEADERS);
        } catch (AuthenticationException|InvalidArgumentException) {
            return $this->failure(401);
        } catch (Throwable) {
            Log::warning('Staging desktop revocation proof unavailable.');

            return $this->failure(503);
        }
    }

    private function failure(int $status): JsonResponse
    {
        return response()->json(['message' => 'No signed revocation was issued.'], $status, self::HEADERS);
    }
}
