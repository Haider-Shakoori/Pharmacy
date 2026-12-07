<?php

namespace App\Services\Licensing;

use RuntimeException;

final readonly class LicenseEntitlementIssuer
{
    private const MAX_TOKEN_BYTES = 8192;

    public function __construct(private OfflineLeaseSigner $signer) {}

    public function issue(LicenseEntitlementClaims $claims): string
    {
        $token = $this->signer->sign($claims->toArray());

        if (strlen($token) > self::MAX_TOKEN_BYTES) {
            throw new RuntimeException('The signed entitlement exceeds the supported envelope size.');
        }

        app(LicenseLeaseObservations::class)->issued($claims);

        return $token;
    }
}
