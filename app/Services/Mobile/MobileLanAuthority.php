<?php

namespace App\Services\Mobile;

use App\Services\Licensing\OfflineLeaseSigner;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

final class MobileLanAuthority
{
    public function __construct(private readonly OfflineLeaseSigner $signer) {}

    public static function origin(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 512 || preg_match('/\s/', $value) || str_contains($value, chr(92))) {
            return null;
        }
        $parts = parse_url($value);
        if (! $parts || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host']) || isset($parts['user'],$parts['pass']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $host = strtolower($parts['host']);
        if (! filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) && ! preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host)) {
            return null;
        }
        $port = $parts['port'] ?? 443;
        if ($port < 1 || $port > 65535) {
            return null;
        }

        return 'https://'.$host.($port === 443 ? '' : ':'.$port);
    }

    public function issue(array $accessPayload, CarbonImmutable $expires): ?string
    {
        // The platform operator explicitly assigns one approved HTTPS origin
        // to the tenant; never trust a device-provided URL.
        $origins = config('pharmacy.mobile.lan_origins', []);
        $origin = self::origin(is_array($origins) ? ($origins[(string) $accessPayload['tenant_id']] ?? null) : null);
        if ($origin === null) {
            return null;
        }

        // LAN gets a separate token, never the cloud bearer or signing key.
        return $this->signer->sign([...$accessPayload, 'purpose' => 'mobile_lan_access', 'origin' => $origin, 'expires_at' => $expires->getTimestamp()]);
    }

    public static function serviceOrigin(): ?string
    {
        return self::origin(config('pharmacy.mobile.lan_service_origin'));
    }

    public static function assertRequest(Request $request, array $payload): void
    {
        $origin = self::serviceOrigin();
        if ($origin === null || self::origin($request->getSchemeAndHttpHost()) !== $origin ||
            ($payload['origin'] ?? null) !== $origin || ! $request->is('api/v1/mobile/sync/*')) {
            throw new AuthenticationException('LAN access is not valid for this server or operation.');
        }
    }
}
