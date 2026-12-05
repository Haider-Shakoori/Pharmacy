<?php

namespace App\Http\Controllers\Platform;

use App\Models\PlatformAdmin;
use App\Services\Licensing\DesktopRecoveryAuthorityRehearsal;
use App\Support\Licensing\DesktopRecoveryStaging;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class DesktopRecoveryStagingController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function __invoke(Request $request): JsonResponse
    {
        // Repeat the fence at dispatch: cached routes must not enable recovery
        // after an environment, configuration, connection or host change.
        if (! DesktopRecoveryStaging::enabled() || ! $request->isSecure()
            || $request->getHost() !== DesktopRecoveryStaging::HOST
            || ! DesktopRecoveryStaging::hasIsolatedResolvedConnection()) {
            return $this->failure(404);
        }

        if (! RateLimiter::attempt('staging-desktop-recovery:ip:'.hash('sha256', (string) $request->ip()), 15, static fn () => true)) {
            return $this->failure(429);
        }

        $guard = Auth::guard('platform');
        $actor = $guard instanceof SessionGuard ? $guard->user() : null;
        if (! $actor instanceof PlatformAdmin) {
            return $this->failure(401);
        }
        if (! RateLimiter::attempt('staging-desktop-recovery:admin:'.hash('sha256', (string) $actor->getKey()), 5, static fn () => true)) {
            return $this->failure(429);
        }
        if (! $request->isJson() || $request->query->all() !== []) {
            return $this->failure(422);
        }
        if (strlen($request->getContent()) > 32768) {
            return $this->failure(413);
        }

        $input = $request->json()->all();
        $password = $input['password'] ?? null;
        if (! $actor->is_active || $guard->viaRemember() || ! is_string($password)
            || $password === '' || strlen($password) > 255) {
            return $this->failure(403);
        }

        try {
            if (! Hash::check($password, $actor->getAuthPassword())) {
                return $this->failure(403);
            }

            foreach (['old_lease' => 8192, 'denial' => 8192, 'replacement' => 8192, 'device' => 128, 'review_digest' => 64] as $field => $limit) {
                $value = $input[$field] ?? null;
                if (! is_string($value) || $value === '' || strlen($value) > $limit) {
                    return $this->failure(422);
                }
            }
            if (preg_match('/\A[a-f0-9]{64}\z/', $input['review_digest']) !== 1) {
                return $this->failure(422);
            }

            Gate::define(DesktopRecoveryAuthorityRehearsal::ABILITY, DesktopRecoveryStaging::approves(...));
            $proof = app(DesktopRecoveryAuthorityRehearsal::class)->record(
                $input['old_lease'],
                $input['denial'],
                $input['replacement'],
                $input['device'],
                $input['review_digest'],
            );
        } catch (AuthorizationException) {
            return $this->failure(403);
        } catch (AuthenticationException|InvalidArgumentException) {
            return $this->failure(422);
        } catch (LogicException) {
            return $this->failure(409);
        } catch (Throwable) {
            // Do not report upstream exception payloads or include the
            // request, password, database bindings or signed envelopes.
            Log::warning('Desktop recovery staging proof unavailable.');

            return $this->failure(503);
        }

        return response()->json(['recovery_proof' => $proof], 200, self::HEADERS);
    }

    private function failure(int $status): JsonResponse
    {
        return response()->json(['message' => 'Recovery was not issued.'], $status, self::HEADERS);
    }
}
