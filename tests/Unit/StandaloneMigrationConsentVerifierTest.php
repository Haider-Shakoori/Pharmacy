<?php

namespace Tests\Unit;

use App\Services\Licensing\DevicePublicKey;
use App\Services\Subscriptions\StandaloneMigrationConsentVerifier;
use PHPUnit\Framework\TestCase;

final class StandaloneMigrationConsentVerifierTest extends TestCase
{
    public function test_device_signature_is_bound_to_exact_review_and_challenge(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        $public = DevicePublicKey::ecdsaP256($details['key']);
        $now = 1800000100;
        $database = '12345678-1234-4123-8123-123456789abc';
        $backup = str_repeat('a', 64);
        $scope = str_repeat('b', 64);
        $source = str_repeat('c', 64);
        $challenge = str_repeat('d', 64);
        $payload = implode("\n", [
            'darmaltoon.standalone.migration-decision.v1', 'tenant', 'subscription', '2', '3',
            'activation', 'device', $database, $backup, $scope, $source, $challenge,
            'consent', (string) $now,
        ]);
        self::assertTrue(openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256));
        $args = [
            $public, 'tenant', 'subscription', 2, 'activation', 'device', $database,
            $backup, $scope, $source, $challenge, true, $now - 10, $now + 100, $now,
            $payload, base64_encode($signature),
        ];
        $verifier = new StandaloneMigrationConsentVerifier;
        self::assertTrue($verifier->matches(...$args));
        foreach ([
            1 => 'another-tenant',
            2 => 'another-subscription',
            3 => 3,
            4 => 'another-activation',
            5 => 'another-device',
            6 => '12345678-1234-4123-8123-123456789abd',
            7 => str_repeat('e', 64),
            8 => str_repeat('e', 64),
            9 => str_repeat('e', 64),
            10 => str_repeat('e', 64),
            11 => false,
            12 => $now + 1,
            13 => $now,
            14 => $now - 1,
            15 => $payload."\n",
            16 => base64_encode(str_repeat('x', 64)),
        ] as $index => $changed) {
            $attempt = $args;
            $attempt[$index] = $changed;
            self::assertFalse($verifier->matches(...$attempt), 'Rejected altered field '.$index);
        }
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($other);
        $otherDetails = openssl_pkey_get_details($other);
        self::assertNotFalse($otherDetails);
        $args[0] = DevicePublicKey::ecdsaP256($otherDetails['key']);
        self::assertFalse($verifier->matches(...$args));
    }
}
