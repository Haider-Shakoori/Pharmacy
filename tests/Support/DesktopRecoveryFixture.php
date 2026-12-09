<?php

namespace Tests\Support;

use App\Services\Licensing\DesktopDenialAuthorityRehearsal;
use App\Services\Licensing\DesktopRecoveryAuthorityRehearsal;
use App\Services\Licensing\DesktopRefreshDenialContract;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use DateTimeImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

trait DesktopRecoveryFixture
{
    private const TENANT = '01J00000000000000000000001';

    private const SUBSCRIPTION = '01J00000000000000000000002';

    private const LICENSE = '01J00000000000000000000003';

    private const ACTIVATION = '01J00000000000000000000004';

    private const ADMIN = '01J00000000000000000000006';

    private const DEVICE = 'fe000000-0000-4000-8000-000000000001';

    private const PASSWORD = 'only-a-disposable-test-password';

    private function initialize(DatabaseManager $database): void
    {
        $db = $database->connection('central');
        $schema = $db->getSchemaBuilder();
        $schema->create('platform_admins', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->string('id')->primary();
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active');
            $table->dateTime('last_login_at')->nullable();
            $table->timestamps();
        });
        $schema->create('tenants', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->string('id')->primary();
            $table->string('status');
        });
        $schema->create('businesses', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->integer('id')->primary();
            $table->string('tenant_id')->unique();
        });
        $schema->create('subscriptions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->string('id')->primary();
            $table->integer('business_id');
            $table->string('status');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
        });
        $schema->create('licenses', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->string('id')->primary();
            $table->string('subscription_id');
            $table->string('status');
            $table->integer('version');
            $table->dateTime('revoked_at')->nullable();
        });
        $schema->create('license_activations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->string('id')->primary();
            $table->string('license_id');
            $table->string('device_id');
            $table->string('platform');
            $table->dateTime('revoked_at')->nullable();
        });

        $prior = Schema::getFacadeApplication();
        $container = new Container;
        $container->instance('db', $database);
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($container);
        try {
            foreach ([
                '2026_12_05_184000_create_desktop_denial_authority_events',
                '2026_12_05_185000_create_desktop_recovery_authority_events',
            ] as $file) {
                $migration = require __DIR__.'/../../database/migrations/'.$file.'.php';
                $migration->up();
            }
        } finally {
            Schema::clearResolvedInstance('db.schema');
            Schema::setFacadeApplication($prior);
        }

        $db->table('platform_admins')->insert([
            'id' => self::ADMIN,
            'email' => 'recovery-admin@example.test',
            'password' => Hash::make(self::PASSWORD),
            'is_active' => true,
        ]);
        $db->table('tenants')->insert(['id' => self::TENANT, 'status' => 'active']);
        $db->table('businesses')->insert(['id' => 1, 'tenant_id' => self::TENANT]);
        $db->table('subscriptions')->insert(['id' => self::SUBSCRIPTION, 'business_id' => 1, 'status' => 'active']);
        $db->table('licenses')->insert(['id' => self::LICENSE, 'subscription_id' => self::SUBSCRIPTION, 'status' => 'active', 'version' => 2]);
        $db->table('license_activations')->insert([
            'id' => self::ACTIVATION, 'license_id' => self::LICENSE, 'platform' => 'windows', 'device_id' => self::DEVICE,
        ]);
    }

    private function candidate(DatabaseManager $database, DateTimeImmutable $now): array
    {
        $signer = app(OfflineLeaseSigner::class);
        $tokens = new SignedTokenVerifier;
        $leaseClaims = [
            'v' => 1, 'purpose' => 'offline_lease', 'platform' => 'windows',
            'plan_code' => 'fixture', 'subscription_status' => 'active',
            'tenant_id' => self::TENANT, 'subscription_id' => self::SUBSCRIPTION, 'license_id' => self::LICENSE,
            'activation_id' => self::ACTIVATION, 'device_id' => self::DEVICE, 'license_version' => 2,
            'issued_at' => $now->getTimestamp() - 120, 'expires_at' => $now->getTimestamp() + 600,
        ];
        $old = $signer->sign($leaseClaims);
        $db = $database->connection('central');
        $db->table('license_activations')->where('id', self::ACTIVATION)->update(['revoked_at' => $now->format('Y-m-d H:i:s')]);
        $denialAuthority = new DesktopDenialAuthorityRehearsal($database, $tokens, new DesktopRefreshDenialContract($tokens));
        $claims = $denialAuthority->record($old, self::DEVICE, $now->modify('-60 seconds'));
        self::assertNotNull($claims);
        $denial = $signer->sign($claims);
        $db->table('license_activations')->where('id', self::ACTIVATION)->update(['revoked_at' => null]);
        $new = $signer->sign(array_replace($leaseClaims, ['issued_at' => $now->getTimestamp() - 30, 'expires_at' => $now->getTimestamp() + 1200]));

        return [$old, $denial, $new, self::DEVICE, DesktopRecoveryAuthorityRehearsal::reviewDigest($old, $denial, $new)];
    }
}
