<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Mobile\MobileDeviceRegistrationService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileSessionLoginController extends Controller
{
    public function __invoke(Request $request, MobileDeviceRegistrationService $registration): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $proof = $request->bearerToken();
        if (! is_string($proof) || $proof === '') {
            throw new AuthenticationException('A mobile activation proof is required.');
        }

        return response()->json(['data' => $registration->loginActivated($proof, $data['email'], $data['password']), 'server_time' => now()->toIso8601String()]);
    }
}
