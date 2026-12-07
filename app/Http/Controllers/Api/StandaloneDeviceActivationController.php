<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Licensing\DevicePublicKey;
use App\Services\Licensing\StandaloneDeviceActivationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class StandaloneDeviceActivationController extends Controller
{
    public function challenge(Request $request, StandaloneDeviceActivationService $activation): JsonResponse
    {
        abort_unless(config('license_standalone_activation.enabled') === true, 404);
        $input = $request->validate($this->rules());

        return response()->json(['data' => $activation->challenge(
            $input['license_key'], $input['device_id'], $this->key($input), $input['mode'] ?? 'standalone',
        )])->header('Cache-Control', 'no-store');
    }

    public function activate(Request $request, StandaloneDeviceActivationService $activation): JsonResponse
    {
        abort_unless(config('license_standalone_activation.enabled') === true, 404);
        $input = $request->validate([
            ...$this->rules(),
            'challenge_token' => ['required', 'string', 'max:8192'],
            'signature' => ['required', 'string', 'max:100'],
        ]);
        $signature = base64_decode($input['signature'], true);
        if ($signature === false || base64_encode($signature) !== $input['signature'] || strlen($signature) > 72) {
            throw ValidationException::withMessages(['signature' => 'Invalid device signature encoding.']);
        }

        return response()->json(['data' => $activation->activate(
            $input['license_key'], $input['device_id'], $this->key($input), $input['challenge_token'], $signature, $input['mode'] ?? 'standalone',
        )])->header('Cache-Control', 'no-store');
    }

    public function refreshChallenge(Request $request, StandaloneDeviceActivationService $activation): JsonResponse
    {
        abort_unless(config('license_standalone_activation.enabled') === true, 404);
        $input = $request->validate($this->refreshRules());

        return response()->json(['data' => $activation->refreshChallenge(
            $input['entitlement_token'], $input['device_id'],
        )])->header('Cache-Control', 'no-store');
    }

    public function refresh(Request $request, StandaloneDeviceActivationService $activation): JsonResponse
    {
        abort_unless(config('license_standalone_activation.enabled') === true, 404);
        $input = $request->validate([
            ...$this->refreshRules(),
            'challenge_token' => ['required', 'string', 'max:8192'],
            'signature' => ['required', 'string', 'max:100'],
        ]);
        $signature = base64_decode($input['signature'], true);
        if ($signature === false || base64_encode($signature) !== $input['signature'] || strlen($signature) > 72) {
            throw ValidationException::withMessages(['signature' => 'Invalid device signature encoding.']);
        }

        return response()->json(['data' => $activation->refresh(
            $input['entitlement_token'], $input['device_id'], $input['challenge_token'], $signature,
        )])->header('Cache-Control', 'no-store');
    }

    public function confirmSetup(Request $request, StandaloneDeviceActivationService $activation): JsonResponse
    {
        abort_unless(config('license_standalone_activation.enabled') === true, 404);
        $input = $request->validate([
            ...$this->refreshRules(),
            'grant_id' => ['required', 'ulid'],
            'database_id' => ['required', 'uuid'],
            'signature' => ['required', 'string', 'max:100'],
        ]);
        $signature = base64_decode($input['signature'], true);
        if ($signature === false || base64_encode($signature) !== $input['signature'] || strlen($signature) > 72) {
            throw ValidationException::withMessages(['signature' => 'Invalid device signature encoding.']);
        }

        return response()->json(['data' => $activation->confirmSetup(
            $input['entitlement_token'], $input['device_id'], $input['grant_id'], $input['database_id'], $signature,
        )])->header('Cache-Control', 'no-store');
    }

    public function migrationChallenge(Request $request, StandaloneDeviceActivationService $activation): JsonResponse
    {
        return $this->migrationReview($request, $activation, false);
    }

    public function migrationDecision(Request $request, StandaloneDeviceActivationService $activation): JsonResponse
    {
        return $this->migrationReview($request, $activation, true);
    }

    private function migrationReview(Request $request, StandaloneDeviceActivationService $activation, bool $decide): JsonResponse
    {
        abort_unless(config('license_standalone_activation.enabled') === true
            && config('edition_transition_evidence.standalone_consent_enabled') === true, 404);
        $input = $request->validate([
            ...$this->refreshRules(),
            'database_id' => ['required', 'uuid'],
            'backup_digest' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            'source_digest' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            ...($decide ? [
                'challenge_id' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
                'decision' => ['required', 'in:consent,withdraw'],
                'payload' => ['required', 'string', 'max:2048'],
                'signature' => ['required', 'string', 'max:100'],
            ] : []),
        ]);
        // Explicit metadata only. Reject additional fields, including artifacts.
        abort_unless(array_diff(array_keys($request->all()), array_keys($input)) === [], 422);

        return response()->json(['data' => $activation->migrationDecision(
            $input['entitlement_token'], $input['device_id'], $input, $decide,
        )])->header('Cache-Control', 'private, no-store');
    }

    public function sessionChallenge(Request $request, StandaloneDeviceActivationService $activation): JsonResponse
    {
        $this->requireConnectedSessions();
        $input = $request->validate([...$this->refreshRules(), 'email' => ['required', 'email', 'max:254']]);

        return response()->json(['data' => $activation->sessionChallenge(
            $input['entitlement_token'], $input['device_id'], $input['email'],
        )])->header('Cache-Control', 'no-store');
    }

    public function signIn(Request $request, StandaloneDeviceActivationService $activation): JsonResponse
    {
        $this->requireConnectedSessions();
        $input = $request->validate([
            ...$this->refreshRules(),
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:200'],
            'challenge_token' => ['required', 'string', 'max:8192'],
            'signature' => ['required', 'string', 'max:100'],
        ]);
        $signature = base64_decode($input['signature'], true);
        if ($signature === false || base64_encode($signature) !== $input['signature'] || strlen($signature) > 72) {
            throw ValidationException::withMessages(['signature' => 'Invalid device signature encoding.']);
        }

        return response()->json(['data' => $activation->signIn(
            $input['entitlement_token'], $input['device_id'], $input['email'], $input['password'], $input['challenge_token'], $signature,
        )])->header('Cache-Control', 'no-store');
    }

    private function requireConnectedSessions(): void
    {
        abort_unless(config('license_standalone_activation.enabled') === true
            && config('license_standalone_activation.connected_windows_enabled') === true, 404);
    }

    private function refreshRules(): array
    {
        return [
            'entitlement_token' => ['required', 'string', 'max:8192'],
            'device_id' => ['required', 'uuid'],
        ];
    }

    private function rules(): array
    {
        return [
            'license_key' => ['required', 'string', 'max:120'],
            'mode' => ['sometimes', 'required', 'string', 'in:standalone,connected'],
            'device_id' => ['required', 'uuid'],
            'key_algorithm' => ['required', 'string', 'in:ed25519,ecdsa-p256-sha256'],
            'public_key' => ['required', 'string', 'max:1024'],
        ];
    }

    private function key(array $input): DevicePublicKey
    {
        try {
            return DevicePublicKey::fromTransport($input['key_algorithm'], $input['public_key']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['public_key' => 'Invalid device public key.']);
        }
    }
}
