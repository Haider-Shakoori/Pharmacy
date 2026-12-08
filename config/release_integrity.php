<?php

return [
    // Dedicated release key, distinct from subscription/license signing keys.
    'public_key' => env('DARMALTOON_RELEASE_PUBLIC_KEY_B64'),
    // Operator-maintained SHA-256 fingerprints of retired raw Ed25519 public keys.
    'revoked_key_fingerprints' => env('DARMALTOON_RELEASE_REVOKED_KEY_FINGERPRINTS', ''),
];
