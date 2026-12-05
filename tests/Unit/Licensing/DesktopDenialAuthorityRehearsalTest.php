<?php

namespace Tests\Unit\Licensing;

use App\Models\PlatformAdmin;
use App\Services\Licensing\DesktopDenialAuthorityRehearsal;
use App\Services\Licensing\DesktopRecoveryAuthorityRehearsal;
use App\Services\Licensing\DesktopRefreshDenialContract;
use App\Services\Licensing\DesktopRefreshRecoveryContract;
use App\Services\Licensing\ExpiredLanReadGrantAuthorityRehearsal;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Gate;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class DesktopDenialAuthorityRehearsalTest extends TestCase
{
    private const TENANT = '01J00000000000000000000001';

    private const SUBSCRIPTION = '01J00000000000000000000002';

    private const LICENSE = '01J00000000000000000000003';

    private const ACTIVATION = '01J00000000000000000000004';

    private const DEVICE = 'fe000000-0000-4000-8000-000000000001';

    private const ADMIN = '01J00000000000000000000006';

    private Connection $central;

    private Connection $tenant;

    private DatabaseManager $database;

    private DesktopDenialAuthorityRehearsal $authority;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = new DateTimeImmutable;
        $this->travelTo($this->now);
        $keys = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keys)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);
        $manager = new Manager;
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'central');
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'tenant');
        $db = $manager->getDatabaseManager();
        $this->database = $db;
        $this->central = $db->connection('central');
        $this->tenant = $db->connection('tenant');
        $tokens = new SignedTokenVerifier;
        $this->authority = new DesktopDenialAuthorityRehearsal($db, $tokens, new DesktopRefreshDenialContract($tokens));

        $schema = $this->central->getSchemaBuilder();
        $schema->create('platform_admins', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->boolean('is_active');
        });
        $schema->create('tenants', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('status');
        });
        $schema->create('businesses', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->string('tenant_id')->unique();
        });
        $schema->create('subscriptions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->integer('business_id');
            $table->string('status');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
        });
        $schema->create('licenses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('subscription_id');
            $table->string('status');
            $table->integer('version');
            $table->dateTime('revoked_at')->nullable();
        });
        $schema->create('license_activations', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('license_id');
            $table->string('device_id');
            $table->string('platform');
            $table->dateTime('revoked_at')->nullable();
        });
        $prior = Schema::getFacadeApplication();
        $app = new Container;
        $app->instance('db', $db);
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($app);
        try {
            foreach ([
                '2026_12_05_184000_create_desktop_denial_authority_events',
                '2026_12_05_185000_create_desktop_recovery_authority_events',
            ] as $file) {
                $migration = require __DIR__.'/../../../database/migrations/'.$file.'.php';
                $migration->up();
            }
        } finally {
            Schema::clearResolvedInstance('db.schema');
            Schema::setFacadeApplication($prior);
        }

        $this->central->table('platform_admins')->insert(['id' => self::ADMIN, 'is_active' => true]);
        $this->central->table('tenants')->insert(['id' => self::TENANT, 'status' => 'active']);
        $this->central->table('businesses')->insert(['id' => 1, 'tenant_id' => self::TENANT]);
        $this->central->table('subscriptions')->insert(['id' => self::SUBSCRIPTION, 'business_id' => 1, 'status' => 'active']);
        $this->central->table('licenses')->insert([
            'id' => self::LICENSE, 'subscription_id' => self::SUBSCRIPTION, 'status' => 'active', 'version' => 2,
        ]);
        $this->central->table('license_activations')->insert([
            'id' => self::ACTIVATION, 'license_id' => self::LICENSE, 'device_id' => self::DEVICE, 'platform' => 'windows',
        ]);
    }

    public function test_healthy_lease_does_not_create_a_denial(): void
    {
        self::assertNull($this->authority->record($this->lease(), self::DEVICE, $this->now));
        self::assertSame(0, $this->central->table(DesktopDenialAuthorityRehearsal::TABLE)->count());
    }

    public function test_exact_revocation_retry_reuses_revision_and_new_confirmed_denial_advances(): void
    {
        $this->central->table('license_activations')->update(['revoked_at' => $this->now->format('Y-m-d H:i:s')]);
        $lease = $this->lease();
        $first = $this->authority->record($lease, self::DEVICE, $this->now);
        $retry = $this->authority->record($lease, self::DEVICE, $this->now->modify('+5 seconds'));

        self::assertSame('activation_revoked', $first['reason']);
        self::assertSame(1, $first['authority_revision']);
        self::assertSame(1, $retry['authority_revision']);

        $this->central->table('licenses')->update(['status' => 'revoked']);
        $later = $this->authority->record($lease, self::DEVICE, $this->now->modify('+6 seconds'));
        self::assertSame('license_revoked', $later['reason']);
        self::assertSame(2, $later['authority_revision']);

        $events = $this->central->table(DesktopDenialAuthorityRehearsal::TABLE)->orderBy('authority_revision')->get();
        self::assertCount(2, $events);
        self::assertSame(hash('sha256', $lease), $events->first()->lease_sha256);
        self::assertArrayNotHasKey('lease_token', (array) $events->first());
        self::assertFalse($this->tenant->getSchemaBuilder()->hasTable(DesktopDenialAuthorityRehearsal::TABLE));
    }

    public function test_signed_but_wrong_tenant_version_and_device_cannot_record(): void
    {
        $this->central->table('licenses')->update(['status' => 'revoked']);
        foreach ([
            $this->lease(['tenant_id' => '01J00000000000000000000005']),
            $this->lease(['license_version' => 1]),
            $this->lease(['device_id' => 'fe000000-0000-4000-8000-000000000002']),
        ] as $lease) {
            try {
                $this->authority->record($lease, self::DEVICE, $this->now);
                self::fail('A signed but incorrectly scoped lease must not create revocation evidence.');
            } catch (AuthenticationException) {
                self::assertSame(0, $this->central->table(DesktopDenialAuthorityRehearsal::TABLE)->count());
            }
        }
    }

    public function test_exact_authorized_retry_returns_the_same_envelope_and_later_revocation_advances(): void
    {
        [$old, $proof, $new, $review] = $this->recoveryCandidate();
        $gate = new Gate(new Container, fn () => null);
        $gate->define(DesktopRecoveryAuthorityRehearsal::ABILITY, function (PlatformAdmin $actor, array $scope, string $digest) use ($review): bool {
            return $actor->getAuthIdentifier() === self::ADMIN && $scope['tenant_id'] === self::TENANT
                && $scope['activation_id'] === self::ACTIVATION && $digest === $review;
        });
        $issuer = $this->recoveryIssuer($gate);
        $token = $issuer->record($old, $proof, $new, self::DEVICE, $review);
        $claims = app(SignedTokenVerifier::class)->verify($token, purpose: DesktopRefreshRecoveryContract::PURPOSE);
        self::assertSame(1, $claims['denial_revision']);
        self::assertSame(2, $claims['authority_revision']);
        self::assertSame(self::ADMIN, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->value('authority_reference_id'));
        self::assertStringNotContainsString($token, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->value('encrypted_proof'));

        $this->travelTo($this->now->modify('+5 seconds'));
        self::assertSame($token, $issuer->record($old, $proof, $new, self::DEVICE, $review));
        self::assertSame(1, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());

        $this->central->table('license_activations')->update(['revoked_at' => $this->now->format('Y-m-d H:i:s')]);
        $nextDenial = $this->authority->record($new, self::DEVICE, $this->now);
        self::assertSame(3, $nextDenial['authority_revision']);
    }

    public function test_recovery_denies_undefined_ability_and_inactive_subscription(): void
    {
        [$old, $proof, $new, $review] = $this->recoveryCandidate();
        $gate = new Gate(new Container, fn () => null);
        try {
            $this->recoveryIssuer($gate)->record($old, $proof, $new, self::DEVICE, $review);
            self::fail('An unavailable recovery ability must fail closed.');
        } catch (AuthorizationException) {
            self::assertSame(0, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());
        }
        $gate->define(DesktopRecoveryAuthorityRehearsal::ABILITY, fn () => true);
        $this->central->table('subscriptions')->update(['status' => 'suspended']);

        try {
            $this->recoveryIssuer($gate)->record($old, $proof, $new, self::DEVICE, $review);
            self::fail('An authorized operator still needs a reactivated subscription.');
        } catch (LogicException) {
            self::assertSame(0, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());
        }
    }

    public function test_recovery_cannot_reinstate_a_lease_past_a_shortened_subscription(): void
    {
        [$old, $proof, $new, $review] = $this->recoveryCandidate();
        $gate = new Gate(new Container, fn () => null);
        $gate->define(DesktopRecoveryAuthorityRehearsal::ABILITY, fn () => true);
        $this->central->table('subscriptions')->update(['ends_at' => now()->addSeconds(15)->format('Y-m-d H:i:s')]);

        try {
            $this->recoveryIssuer($gate)->record($old, $proof, $new, self::DEVICE, $review);
            self::fail('Recovery must not extend a contracted expiration.');
        } catch (LogicException) {
            self::assertSame(0, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());
        }
    }

    public function test_retry_does_not_reissue_or_return_proof_after_the_scope_changes(): void
    {
        [$old, $proof, $new, $review] = $this->recoveryCandidate();
        $gate = new Gate(new Container, fn () => null);
        $gate->define(DesktopRecoveryAuthorityRehearsal::ABILITY, fn () => true);
        $issuer = $this->recoveryIssuer($gate);
        $issuer->record($old, $proof, $new, self::DEVICE, $review);

        $changed = $this->lease(['issued_at' => $this->now->getTimestamp() - 20]);
        try {
            $issuer->record($old, $proof, $changed, self::DEVICE, DesktopRecoveryAuthorityRehearsal::reviewDigest($old, $proof, $changed));
            self::fail('A different replacement must not get the old signed response.');
        } catch (LogicException) {
            self::assertSame(1, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());
        }

        $this->central->table('subscriptions')->update(['status' => 'suspended']);
        try {
            $issuer->record($old, $proof, $new, self::DEVICE, $review);
            self::fail('An exact retry must still verify the current subscription.');
        } catch (LogicException) {
            self::assertSame(1, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());
        }
    }

    public function test_retry_refuses_an_expired_proof_without_advancing_the_sequence(): void
    {
        [$old, $proof] = $this->recoveryCandidate();
        $new = $this->lease([
            'issued_at' => $this->now->getTimestamp() - 30,
            'expires_at' => $this->now->getTimestamp() + 1800,
        ]);
        $review = DesktopRecoveryAuthorityRehearsal::reviewDigest($old, $proof, $new);
        $gate = new Gate(new Container, fn () => null);
        $gate->define(DesktopRecoveryAuthorityRehearsal::ABILITY, fn () => true);
        $issuer = $this->recoveryIssuer($gate);
        $issuer->record($old, $proof, $new, self::DEVICE, $review);
        $this->travelTo($this->now->modify('+900 seconds'));

        try {
            $issuer->record($old, $proof, $new, self::DEVICE, $review);
            self::fail('An expired recovery proof must not reissue.');
        } catch (LogicException) {
            self::assertSame(1, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());
            self::assertSame(2, (int) $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->value('authority_revision'));
        }
    }

    public function test_archive_grant_is_scoped_and_uses_only_the_independent_key(): void
    {
        $this->expiredArchiveLease();
        $lease = $this->lease([
            'plan_code' => 'fixture', 'subscription_status' => 'active',
            'expires_at' => $this->now->getTimestamp(),
        ]);
        $until = $this->now->getTimestamp() + 900;
        $expectedScope = [
            'tenant_id' => self::TENANT, 'subscription_id' => self::SUBSCRIPTION, 'license_id' => self::LICENSE,
            'activation_id' => self::ACTIVATION, 'license_version' => 2, 'device_id' => self::DEVICE,
            'server_id' => 'archive-server-php-fixture', 'terminal_id' => 'archive-report-terminal', 'user_id' => 'archive-user', 'role' => 'manager',
            'permission' => 'reports.view',
        ];
        $gate = new Gate(new Container, fn () => null);
        $digest = hash('sha256', json_encode(['lan_expired_read', hash('sha256', $lease), $expectedScope, $until], JSON_THROW_ON_ERROR));
        $gate->define(ExpiredLanReadGrantAuthorityRehearsal::ABILITY,
            fn (PlatformAdmin $operator, array $scope, string $review, int $deadline): bool => $operator->getAuthIdentifier() === self::ADMIN
                && $scope === $expectedScope && $review === $digest && $deadline === $until);
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $token = $this->archiveIssuer($gate)->issue($lease, 'archive-server-php-fixture', 'archive-report-terminal', 'archive-user', 'manager', $until, $seed);
        [$prefix, $payload, $signature] = explode('.', $token);
        $decode = static fn (string $value): string => base64_decode(strtr($value, '-_', '+/'), true);
        self::assertSame('v1', $prefix);
        $body = $decode($payload);
        $sig = $decode($signature);
        $key = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
        self::assertTrue(sodium_crypto_sign_verify_detached($sig, $body, $key));
        self::assertFalse(sodium_crypto_sign_verify_detached($sig, $body, base64_decode(config('pharmacy.license.signing_public_key'), true)));
        self::assertSame(['v' => 1, 'purpose' => 'lan_expired_read', ...$expectedScope, 'issued_at' => $this->now->getTimestamp(), 'expires_at' => $until],
            json_decode($body, true, 4, JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->central->table(DesktopDenialAuthorityRehearsal::TABLE)->count());
        self::assertSame(0, $this->central->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());

        if (getenv('DARMALTOON_EXPORT_SYNTHETIC_ARCHIVE') === '1') {
            $root = getenv('RUNNER_TEMP');
            self::assertSame('true', getenv('GITHUB_ACTIONS'));
            self::assertSame('github-hosted', getenv('RUNNER_ENVIRONMENT'));
            self::assertIsString($root);
            self::assertStringStartsWith('/', $root);
            self::assertDirectoryExists($root);
            self::assertFalse(is_link($root));
            $file = fopen($root.'/darmaltoon-lan-archive-vector.json', 'x');
            self::assertIsResource($file);
            try {
                $vector = json_encode([
                    'public_key' => config('pharmacy.license.signing_public_key'),
                    'archive_public_key' => base64_encode($key),
                    'device' => self::DEVICE,
                    'verified_at' => $this->now->getTimestamp() - 30,
                    'lease' => $lease,
                    'archive_grant' => $token,
                ], JSON_THROW_ON_ERROR);
                self::assertSame(strlen($vector), fwrite($file, $vector));
            } finally {
                fclose($file);
            }
        }

        $this->expectException(AuthorizationException::class);
        $this->archiveIssuer($gate)->issue($lease, 'archive-server-php-fixture', 'other-terminal', 'archive-user', 'manager', $until, $seed);
    }

    public function test_archive_requires_an_active_admin_explicit_approval_and_an_expired_not_denied_license(): void
    {
        $lease = $this->expiredArchiveLease();
        $now = $this->now->getTimestamp();
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $gate = new Gate(new Container, fn () => null);
        $issue = fn (string $lease, int $until): string => $this->archiveIssuer($gate)->issue($lease, 's', 't', 'u', 'r', $until, $seed);
        $reject = static function (callable $attempt): void {
            try {
                $attempt();
                self::fail('The unapproved or ineligible archive request was signed.');
            } catch (AuthorizationException) {
                self::assertTrue(true);
            }
        };
        $reject(fn () => $issue($lease, $now + 60)); // No registered review policy.
        $gate->define(ExpiredLanReadGrantAuthorityRehearsal::ABILITY, fn () => true);
        $reject(fn () => $issue($lease, $now));
        $reject(fn () => $issue($lease, $now + 86401));
        $reject(fn () => $issue($this->lease(['license_version' => 1, 'expires_at' => $now - 30]), $now + 60));
        $reject(fn () => $issue($this->lease(), $now + 60)); // Lease is still valid.
        $this->central->table('platform_admins')->update(['is_active' => false]);
        $reject(fn () => $issue($lease, $now + 60));
        $this->central->table('platform_admins')->update(['is_active' => true]);

        foreach (['active', 'suspended', 'cancelled'] as $status) {
            $this->central->table('subscriptions')->update(['status' => $status]);
            $reject(fn () => $issue($lease, $now + 60));
        }
        $this->central->table('subscriptions')->update(['status' => 'expired']);
        $this->central->table('license_activations')->update(['revoked_at' => now()]);
        $reject(fn () => $issue($lease, $now + 60));
        self::assertNotNull($this->authority->record($lease, self::DEVICE, $this->now));
        $this->central->table('license_activations')->update(['revoked_at' => null]);
        $reject(fn () => $issue($lease, $now + 60));
    }

    public function test_archive_issuer_rejects_reuse_of_the_online_signing_key(): void
    {
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $keys = sodium_crypto_sign_seed_keypair($seed);
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keys)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);
        $lease = $this->expiredArchiveLease();
        $gate = new Gate(new Container, fn () => null);
        $gate->define(ExpiredLanReadGrantAuthorityRehearsal::ABILITY, fn () => true);
        $this->expectExceptionMessage('Archive signing requires a separate key');
        $this->archiveIssuer($gate)->issue($lease, 's', 't', 'u', 'r', $this->now->getTimestamp() + 60, $seed);
    }

    private function expiredArchiveLease(): string
    {
        $this->central->table('subscriptions')->update(['status' => 'expired', 'ends_at' => now()->subMinute()->format('Y-m-d H:i:s')]);

        return $this->lease(['expires_at' => $this->now->getTimestamp() - 60]);
    }

    private function archiveIssuer(Gate $gate): ExpiredLanReadGrantAuthorityRehearsal
    {
        $actor = new PlatformAdmin;
        $actor->forceFill(['id' => self::ADMIN]);
        $guard = $this->createMock(SessionGuard::class);
        $guard->method('user')->willReturn($actor);
        $guard->method('viaRemember')->willReturn(false);
        $auth = $this->createMock(AuthFactory::class);
        $auth->method('guard')->with('platform')->willReturn($guard);

        return new ExpiredLanReadGrantAuthorityRehearsal($this->database, $auth, $gate, new SignedTokenVerifier);
    }

    private function recoveryCandidate(): array
    {
        $old = $this->lease();
        $this->central->table('license_activations')->update(['revoked_at' => $this->now->modify('-60 seconds')->format('Y-m-d H:i:s')]);
        $denial = $this->authority->record($old, self::DEVICE, $this->now->modify('-60 seconds'));
        self::assertNotNull($denial);
        $proof = app(OfflineLeaseSigner::class)->sign($denial);
        $this->central->table('license_activations')->update(['revoked_at' => null]);
        $new = $this->lease(['issued_at' => $this->now->getTimestamp() - 30]);

        return [$old, $proof, $new, DesktopRecoveryAuthorityRehearsal::reviewDigest($old, $proof, $new)];
    }

    private function recoveryIssuer(Gate $gate): DesktopRecoveryAuthorityRehearsal
    {
        $actor = new PlatformAdmin;
        $actor->forceFill(['id' => self::ADMIN]);
        $guard = $this->createMock(SessionGuard::class);
        $guard->method('user')->willReturn($actor);
        $guard->method('viaRemember')->willReturn(false);
        $auth = $this->createMock(AuthFactory::class);
        $auth->method('guard')->with('platform')->willReturn($guard);
        $tokens = new SignedTokenVerifier;

        return new DesktopRecoveryAuthorityRehearsal(
            $this->database,
            $auth,
            $gate,
            $tokens,
            new DesktopRefreshRecoveryContract($tokens),
            app(OfflineLeaseSigner::class),
            new Encrypter(str_repeat("\x31", 32), 'AES-256-CBC'),
        );
    }

    private function lease(array $overrides = []): string
    {
        return app(OfflineLeaseSigner::class)->sign(array_replace([
            'v' => 1, 'purpose' => 'offline_lease', 'platform' => 'windows',
            'tenant_id' => self::TENANT, 'subscription_id' => self::SUBSCRIPTION, 'license_id' => self::LICENSE,
            'activation_id' => self::ACTIVATION, 'device_id' => self::DEVICE, 'license_version' => 2,
            'issued_at' => $this->now->getTimestamp() - 120, 'expires_at' => $this->now->getTimestamp() + 60,
        ], $overrides));
    }
}
