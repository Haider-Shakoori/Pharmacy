<?php

namespace Tests\Unit\Licensing;

use App\Services\Licensing\DesktopDenialAuthorityRehearsal;
use App\Services\Licensing\DesktopRefreshDenialContract;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use DateTimeImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DesktopDenialAuthorityRehearsalTest extends TestCase
{
    private const TENANT = '01J00000000000000000000001';

    private const SUBSCRIPTION = '01J00000000000000000000002';

    private const LICENSE = '01J00000000000000000000003';

    private const ACTIVATION = '01J00000000000000000000004';

    private const DEVICE = 'fe000000-0000-4000-8000-000000000001';

    private Connection $central;

    private Connection $tenant;

    private DesktopDenialAuthorityRehearsal $authority;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = new DateTimeImmutable;
        $keys = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keys)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);
        $manager = new Manager;
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'central');
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'tenant');
        $db = $manager->getDatabaseManager();
        $this->central = $db->connection('central');
        $this->tenant = $db->connection('tenant');
        $tokens = new SignedTokenVerifier;
        $this->authority = new DesktopDenialAuthorityRehearsal($db, $tokens, new DesktopRefreshDenialContract($tokens));

        $schema = $this->central->getSchemaBuilder();
        $schema->create('businesses', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->string('tenant_id')->unique();
        });
        $schema->create('subscriptions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->integer('business_id');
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
            $migration = require __DIR__.'/../../../database/migrations/2026_12_05_184000_create_desktop_denial_authority_events.php';
            $migration->up();
        } finally {
            Schema::clearResolvedInstance('db.schema');
            Schema::setFacadeApplication($prior);
        }

        $this->central->table('businesses')->insert(['id' => 1, 'tenant_id' => self::TENANT]);
        $this->central->table('subscriptions')->insert(['id' => self::SUBSCRIPTION, 'business_id' => 1]);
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
