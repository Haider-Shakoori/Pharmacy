<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Licensing\DevicePublicKey;
use App\Services\Mobile\ReleasedMobileAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ReleasedMobileActivationController extends Controller
{
    public function challenge(Request $request, ReleasedMobileAccessService $access): JsonResponse
    {
        return $this->registration($request, $access, false);
    }

    public function complete(Request $request, ReleasedMobileAccessService $access): JsonResponse
    {
        return $this->registration($request, $access, true);
    }

    public function refreshChallenge(Request $request, ReleasedMobileAccessService $access): JsonResponse
    {
        return $this->refresh($request, $access, false);
    }

    public function refreshComplete(Request $request, ReleasedMobileAccessService $access): JsonResponse
    {
        return $this->refresh($request, $access, true);
    }

    public function migrationReview(Request $request, ReleasedMobileAccessService $access): JsonResponse
    {
        return $this->migration($request, $access, 'review');
    }

    public function migrationChallenge(Request $request, ReleasedMobileAccessService $access): JsonResponse
    {
        return $this->migration($request, $access, 'challenge');
    }

    public function migrationDecision(Request $request, ReleasedMobileAccessService $access): JsonResponse
    {
        return $this->migration($request, $access, 'decision');
    }

    private function migration(Request $request, ReleasedMobileAccessService $access, string $phase): JsonResponse
    {
        abort_unless(config('license_released_mobile.enabled') === true
            && config('edition_transition_evidence.mobile_consent_enabled') === true, 404);
        $data = $request->validate([
            'source_manifest_digest' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            ...($phase !== 'review' ? [
                'scope_digest' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
                'decision' => ['required', 'in:consent,withdraw'],
            ] : []),
            ...($phase === 'decision' ? [...$this->proofRules(), 'password' => ['required', 'string', 'max:200']] : []),
        ]);
        abort_unless(array_diff(array_keys($request->all()), array_keys($data)) === [], 422);
        if ($phase === 'decision') {
            $data['signature'] = $this->signature($data['signature']);
        }

        return response()->json(['data' => $access->migrationReview($request->bearerToken() ?? '', $data, $phase)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function registration(Request $request, ReleasedMobileAccessService $access, bool $complete): JsonResponse
    {
        abort_unless(config('license_released_mobile.enabled') === true, 404);
        $data = $request->validate([
            'license_key' => ['required', 'string', 'max:120'], 'platform' => ['required', 'in:android,ios'],
            'device_id' => ['required', 'uuid'], 'key_algorithm' => ['required', 'string', 'max:32'],
            'public_key' => ['required', 'string', 'max:1024'], 'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
            ...($complete ? $this->proofRules() : []),
        ]);
        try {
            $key = DevicePublicKey::fromTransport($data['key_algorithm'], $data['public_key']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['public_key' => 'Invalid device public key.']);
        }

        return response()->json(['data' => $access->registration($data['license_key'], $data['platform'], $data['device_id'],
            $key, $data['email'], $data['password'], $complete ? $data['challenge_token'] : null,
            $complete ? $this->signature($data['signature']) : null)])->header('Cache-Control', 'no-store');
    }

    private function refresh(Request $request, ReleasedMobileAccessService $access, bool $complete): JsonResponse
    {
        abort_unless(config('license_released_mobile.enabled') === true, 404);
        $data = $request->validate(['device_id' => ['required', 'uuid'], ...($complete ? $this->proofRules() : [])]);
        $token = $request->bearerToken() ?? '';

        return response()->json(['data' => $access->refresh($token, $data['device_id'],
            $complete ? $data['challenge_token'] : null, $complete ? $this->signature($data['signature']) : null)])
            ->header('Cache-Control', 'no-store');
    }

    private function proofRules(): array
    {
        return ['challenge_token' => ['required', 'string', 'max:8192'], 'signature' => ['required', 'string', 'max:100']];
    }

    private function signature(string $text): string
    {
        $raw = base64_decode($text, true);
        if ($raw === false || base64_encode($raw) !== $text || strlen($raw) > 72) {
            throw ValidationException::withMessages(['signature' => 'Invalid device proof encoding.']);
        }

        return $raw;
    }
}
