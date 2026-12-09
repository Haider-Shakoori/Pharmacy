<?php

namespace App\Services\Licensing;

final class ReleasePublicSignature
{
    public function matches(string $message, string $signature, string $publicKey): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached')
            && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
    }
}
