<?php

namespace App\Services\Licensing;

use App\Models\PlatformAdmin;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SensitiveParameter;

/**
 * Deliberately unregistered. A future adapter must reauthenticate the operator and
 * authorize the exact grant against a durable, audited review before delivery.
 * It also needs independent evidence of terminal and user eligibility: the
 * archive must still verify both against its own SQLite snapshot at use time.
 */
final readonly class ExpiredLanReadGrantAuthorityRehearsal
{
    public const ABILITY = 'licensing.approve-expired-lan-archive';

    public const PURPOSE = 'lan_expired_read';

    public function __construct(
        private DatabaseManager $database,
        private AuthFactory $auth,
        private Gate $gate,
        private SignedTokenVerifier $tokens,
    ) {}

    public function issue(
        string $lease,
        string $server,
        string $terminal,
        string $user,
        string $role,
        int $approvedUntil,
        #[SensitiveParameter] string $archiveSeed,
    ): string {
        $guard = $this->auth->guard('platform');
        $actor = $guard instanceof SessionGuard ? $guard->user() : null;
        $actorId = $actor instanceof PlatformAdmin ? $actor->getAuthIdentifier() : null;
        if (! self::isUlid($actorId) || $guard->viaRemember() || ! $this->gate->has(self::ABILITY)) {
            throw new AuthorizationException('An authenticated platform administrator must approve archive access.');
        }

        $claims = $this->tokens->verify($lease, purpose: 'offline_lease', allowExpired: true);
        $scope = [];
        foreach (['tenant_id', 'subscription_id', 'license_id', 'activation_id'] as $name) {
            $value = $claims[$name] ?? null;
            if (! self::isUlid($value)) {
                throw new AuthorizationException('The lease has no exact Windows activation scope.');
            }
            $scope[$name] = $value;
        }

        $version = $claims['license_version'] ?? null;
        $device = $claims['device_id'] ?? null;
        if (($claims['platform'] ?? null) !== 'windows' || ! is_int($version) || $version < 1 || $version > 2147483647
            || ! is_string($device) || ! is_int($claims['issued_at'] ?? null) || ! is_int($claims['expires_at'] ?? null)) {
            throw new AuthorizationException('The lease has no exact Windows activation scope.');
        }

        foreach ([$device, $server, $terminal, $user, $role] as $value) {
            if (preg_match('/\A[!-~]{1,128}\z/D', $value) !== 1) {
                throw new AuthorizationException('The archive scope contains an invalid identifier.');
            }
        }

        $scope = [
            ...$scope,
            'license_version' => $version,
            'device_id' => $device,
            'server_id' => $server,
            'terminal_id' => $terminal,
            'user_id' => $user,
            'role' => $role,
            'permission' => 'reports.view',
        ];
        $review = hash('sha256', json_encode([
            self::PURPOSE, hash('sha256', $lease), $scope, $approvedUntil,
        ], JSON_THROW_ON_ERROR));

        $db = $this->database->connection('central');
        if ($db->getName() !== 'central' || $db->transactionLevel() !== 0) {
            throw new LogicException('Archive rehearsal requires a fresh central transaction.');
        }

        return $db->transaction(function () use ($db, $actor, $actorId, $review, $scope, $claims, $approvedUntil, $archiveSeed): string {
            $admin = $db->table('platform_admins')->where('id', $actorId)->lockForUpdate()->first(['id', 'is_active']);
            if ($admin === null || $admin->id !== $actorId || ! in_array($admin->is_active, [true, 1, '1'], true)) {
                throw new AuthorizationException('Archive access requires a current platform administrator.');
            }
            $this->gate->forUser($actor)->authorize(self::ABILITY, [$scope, $review, $approvedUntil]);

            $tenant = $db->table('tenants')->where('id', $scope['tenant_id'])->lockForUpdate()->first(['id', 'status']);
            $business = $db->table('businesses')->where('tenant_id', $scope['tenant_id'])->lockForUpdate()->first(['id', 'tenant_id']);
            $subscription = $business === null ? null : $db->table('subscriptions')->where('id', $scope['subscription_id'])
                ->where('business_id', $business->id)->lockForUpdate()->first(['id', 'status', 'ends_at']);
            $license = $subscription === null ? null : $db->table('licenses')->where('id', $scope['license_id'])
                ->where('subscription_id', $subscription->id)->lockForUpdate()->first(['id', 'status', 'version', 'revoked_at']);
            $activation = $license === null ? null : $db->table('license_activations')->where('id', $scope['activation_id'])
                ->where('license_id', $license->id)->lockForUpdate()->first(['id', 'device_id', 'platform', 'revoked_at']);

            $now = now()->toImmutable();
            $issuedAt = $now->getTimestamp();
            $endsAt = $subscription?->ends_at === null ? null : (new DateTimeImmutable($subscription->ends_at, $now->getTimezone()))->getTimestamp();
            if ($tenant === null || $tenant->id !== $scope['tenant_id'] || $tenant->status !== 'active'
                || $business === null || $business->tenant_id !== $scope['tenant_id']
                || $subscription === null || $subscription->id !== $scope['subscription_id'] || $subscription->status !== 'expired'
                || $endsAt === null || $endsAt > $issuedAt || $claims['issued_at'] >= $endsAt || $claims['expires_at'] > $issuedAt
                || $approvedUntil <= $issuedAt || $approvedUntil > $issuedAt + 86400
                || $license === null || $license->id !== $scope['license_id'] || $license->status !== 'active' || $license->revoked_at !== null
                || (string) $license->version !== (string) $scope['license_version']
                || $activation === null || $activation->id !== $scope['activation_id'] || $activation->device_id !== $scope['device_id']
                || $activation->platform !== 'windows' || $activation->revoked_at !== null) {
                throw new AuthorizationException('This Windows activation is not eligible for expired archive access.');
            }

            // A denial history stays ineligible in this rehearsal, including after
            // reactivation. Allowing a later recovery requires its own review.
            $denial = $db->table(DesktopDenialAuthorityRehearsal::TABLE)->where('activation_id', $scope['activation_id'])
                ->lockForUpdate()->first(['activation_id']);
            if ($denial !== null) {
                throw new AuthorizationException('This Windows activation is not eligible for expired archive access.');
            }

            return $this->sign([
                'v' => 1,
                'purpose' => self::PURPOSE,
                ...$scope,
                'issued_at' => $issuedAt,
                'expires_at' => $approvedUntil,
            ], $archiveSeed);
        });
    }

    private function sign(array $payload, #[SensitiveParameter] string $seed): string
    {
        if (strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new LogicException('The isolated archive signing key is unavailable.');
        }

        $keys = sodium_crypto_sign_seed_keypair($seed);
        $secret = sodium_crypto_sign_secretkey($keys);
        try {
            $onlineKey = base64_decode((string) config('pharmacy.license.signing_public_key'), true);
            if ($onlineKey === false || strlen($onlineKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || hash_equals($onlineKey, sodium_crypto_sign_publickey($keys))) {
                throw new LogicException('Archive signing requires a separate key from the online licensing authority.');
            }

            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

            return 'v1.'.$encode($body).'.'.$encode(sodium_crypto_sign_detached($body, $secret));
        } finally {
            sodium_memzero($secret);
            sodium_memzero($keys);
        }
    }

    private static function isUlid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $value) === 1;
    }
}
