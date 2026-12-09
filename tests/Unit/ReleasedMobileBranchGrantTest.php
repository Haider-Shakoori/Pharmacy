<?php

namespace Tests\Unit;

use App\Services\Branches\ReleasedMobileBranchGrant;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use Illuminate\Auth\AuthenticationException;
use Tests\TestCase;

final class ReleasedMobileBranchGrantTest extends TestCase
{
    public function test_grant_is_disabled_by_default_and_bounded_to_device_proof_session(): void
    {
        $keys = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keys)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);
        $issuer = app(ReleasedMobileBranchGrant::class);
        $signer = app(OfflineLeaseSigner::class);
        $verifier = app(SignedTokenVerifier::class);
        $now = now()->getTimestamp();
        $identity = [
            'v' => 1, 'tenant_id' => 't', 'subscription_id' => 's',
            'license_id' => 'l', 'license_version' => 1, 'entitlement_version' => 2,
            'activation_id' => 'a', 'device_id' => 'd', 'platform' => 'android',
            'device_key_fingerprint' => str_repeat('a', 64), 'issued_at' => $now,
        ];
        $user = ['user_id' => 7, 'session_version' => 3, 'permissions' => ['pos.sell']];
        $access = $signer->sign([...$identity, ...$user, 'purpose' => 'released_mobile_access', 'expires_at' => $now + 600]);
        $entitlement = $signer->sign([...$identity, 'purpose' => 'license_entitlements', 'expires_at' => $now + 3600,
            'subscription_expires_at' => $now + 7200, 'policy' => ['mobile' => true, 'offline_verification_seconds' => 3600]]);
        $sessionClaims = [...$identity, ...$user, 'purpose' => 'released_mobile_offline_session',
            'entitlement_sha256' => hash('sha256', $entitlement), 'expires_at' => $now + 3600];
        $session = $signer->sign($sessionClaims);
        $scope = [
            'schema_version' => 1, 'tenant_id' => 't', 'user_id' => '7', 'mode' => 'assigned',
            'revision' => str_repeat('b', 64), 'permissions' => ['pos.sell'],
            'branch_ids' => ['b'], 'location_ids' => ['x'],
            'locations' => [['id' => 'x', 'branch_id' => 'b']],
        ];
        self::assertFalse(config('pharmacy.branch_management.mobile_offline_grants'));
        self::assertNull($issuer->issue($scope, '', '', ''));
        config(['pharmacy.branch_management.mobile_offline_grants' => true]);
        $grant = $issuer->issue($scope, $access, $entitlement, $session);
        self::assertNotNull($grant);
        $claims = $verifier->verify($grant, ReleasedMobileBranchGrant::PURPOSE);
        self::assertSame($scope['revision'], $claims['revision']);
        self::assertSame($scope['locations'], $claims['locations']);
        self::assertSame($now + 600, $claims['expires_at']);
        self::assertSame('7', $claims['user_id']);
        self::assertSame(hash('sha256', $access), $claims['session_sha256']);
        self::assertSame(hash('sha256', $entitlement), $claims['activation_lease_sha256']);
        self::assertSame(hash('sha256', $session), $claims['offline_session_sha256']);
        self::assertNull($issuer->issue([...$scope, 'branch_ids' => [], 'location_ids' => [], 'locations' => []], $access, $entitlement, $session));
        foreach ([
            [$scope, $signer->sign([...$sessionClaims, 'session_version' => 4])],
            [$scope, $signer->sign([...$sessionClaims, 'entitlement_sha256' => str_repeat('c', 64)])],
            [[...$scope, 'permissions' => ['users.manage']], $session],
            [[...$scope, 'tenant_id' => 'other'], $session],
        ] as [$changedScope, $changedSession]) {
            try {
                $issuer->issue($changedScope, $access, $entitlement, $changedSession);
                self::fail('Mismatched branch authority accepted.');
            } catch (AuthenticationException) {
                self::assertTrue(true);
            }
        }
    }
}
