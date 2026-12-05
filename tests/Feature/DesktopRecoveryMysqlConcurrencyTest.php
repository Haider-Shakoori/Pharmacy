<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use App\Services\Licensing\DesktopDenialAuthorityRehearsal;
use App\Services\Licensing\DesktopRecoveryAuthorityRehearsal;
use App\Services\Licensing\DesktopRefreshDenialContract;
use App\Services\Licensing\DesktopRefreshRecoveryContract;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use DateTimeImmutable;
use Illuminate\Auth\Access\Gate;
use Illuminate\Auth\SessionGuard;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;
use Throwable;

final class DesktopRecoveryMysqlConcurrencyTest extends TestCase
{
    /** Only this disposable, loopback CI service may be written to. */
    private const CONFIG = [
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 33306,
        'database' => 'darmaltoon_recovery_test', 'username' => 'darmaltoon_recovery_runner',
        'password' => 'disposable-recovery-fixture-only', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
    ];

    private const TENANT = '01J00000000000000000000001';

    private const SUBSCRIPTION = '01J00000000000000000000002';

    private const LICENSE = '01J00000000000000000000003';

    private const ACTIVATION = '01J00000000000000000000004';

    private const ADMIN = '01J00000000000000000000006';

    private const DEVICE = 'fe000000-0000-4000-8000-000000000001';

    public function test_competing_innodb_recovery_reuses_exact_committed_proof(): void
    {
        if (getenv('DARMALTOON_MYSQL_RECOVERY_TEST') !== '1') {
            self::markTestSkipped('Requires the dedicated disposable loopback MySQL recovery fixture.');
        }

        self::assertTrue(function_exists('pcntl_fork'));
        $now = new DateTimeImmutable;
        $this->travelTo($now);
        $keys = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keys)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);
        $fixture = $this->database();
        $setup = $fixture->connection('central');
        try {
            $identity = $setup->selectOne('SELECT DATABASE() AS db_name, CURRENT_USER() AS db_user');
            self::assertSame(self::CONFIG['database'], $identity->db_name);
            self::assertStringStartsWith(self::CONFIG['username'].'@', $identity->db_user);
            self::assertSame([], $setup->select('SHOW TABLES'), 'Refusing to initialize a nonempty fixture.');
            $this->initialize($fixture);
            $request = $this->candidate($fixture, $now);
        } finally {
            $setup->disconnect();
        }

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($sockets);
        [$parent, $child] = $sockets;
        stream_set_timeout($parent, 20);
        stream_set_timeout($child, 20);
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            fclose($parent);

            exit($this->compete($child, $request));
        }

        fclose($child);
        $writer = $this->database();
        try {
            // The Gate runs after the writer locked the exact Platform admin.
            // The other PHP process attempts the actual service under that lock.
            $issuer = $this->issuer($writer, function () use ($parent): bool {
                $this->send($parent, 'start');
                self::assertSame('lock_wait', $this->receive($parent));

                return true;
            });
            $proof = $issuer->record(...$request);
            $this->send($parent, 'retry');
            self::assertSame(hash('sha256', $proof), $this->receive($parent));
            $events = $writer->connection('central')->table(DesktopRecoveryAuthorityRehearsal::TABLE);
            self::assertSame(1, $events->count());
            self::assertSame(2, (int) $events->value('authority_revision'));
            self::assertSame(1, (int) $events->value('denial_revision'));
        } finally {
            $writer->disconnect('central');
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }

        self::assertTrue(pcntl_wifexited($status));
        self::assertSame(0, pcntl_wexitstatus($status));
    }

    /** @param  resource  $socket */
    private function compete($socket, array $request): int
    {
        $database = $this->database();
        try {
            if ($this->receive($socket) !== 'start') {
                throw new RuntimeException('The starting synchronization was lost.');
            }

            $database->connection('central')->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $noSigning = new class extends OfflineLeaseSigner
            {
                public function sign(array $payload): string
                {
                    throw new RuntimeException('The competing caller must never sign another recovery.');
                }
            };
            $issuer = $this->issuer($database, fn () => true, $noSigning);
            try {
                $issuer->record(...$request);
                throw new RuntimeException('The contender passed before the first transaction released the lock.');
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) {
                    throw $exception;
                }
            }

            $this->send($socket, 'lock_wait');
            if ($this->receive($socket) !== 'retry') {
                throw new RuntimeException('The retry synchronization was lost.');
            }
            $this->send($socket, hash('sha256', $issuer->record(...$request)));

            return 0;
        } catch (Throwable $exception) {
            try {
                $this->send($socket, 'child_error:'.$exception::class);
            } catch (RuntimeException) {
                // The parent may already have closed the socket.
            }

            return 1;
        } finally {
            $database->disconnect('central');
            fclose($socket);
        }
    }

    private function database(): DatabaseManager
    {
        $manager = new Manager;
        $manager->addConnection(self::CONFIG, 'central');

        return $manager->getDatabaseManager();
    }

    private function initialize(DatabaseManager $database): void
    {
        $db = $database->connection('central');
        $schema = $db->getSchemaBuilder();
        $schema->create('platform_admins', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->string('id')->primary();
            $table->boolean('is_active');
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

        $db->table('platform_admins')->insert(['id' => self::ADMIN, 'is_active' => true]);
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
        $new = $signer->sign(array_replace($leaseClaims, ['issued_at' => $now->getTimestamp() - 30]));

        return [$old, $denial, $new, self::DEVICE, DesktopRecoveryAuthorityRehearsal::reviewDigest($old, $denial, $new)];
    }

    private function issuer(DatabaseManager $database, callable $allow, ?OfflineLeaseSigner $signer = null): DesktopRecoveryAuthorityRehearsal
    {
        $actor = new PlatformAdmin;
        $actor->forceFill(['id' => self::ADMIN]);
        $guard = $this->createStub(SessionGuard::class);
        $guard->method('user')->willReturn($actor);
        $guard->method('viaRemember')->willReturn(false);
        $auth = $this->createStub(AuthFactory::class);
        $auth->method('guard')->willReturn($guard);
        $gate = new Gate(new Container, fn () => null);
        $gate->define(DesktopRecoveryAuthorityRehearsal::ABILITY, $allow);
        $tokens = new SignedTokenVerifier;

        return new DesktopRecoveryAuthorityRehearsal(
            $database,
            $auth,
            $gate,
            $tokens,
            new DesktopRefreshRecoveryContract($tokens),
            $signer ?? app(OfflineLeaseSigner::class),
            new Encrypter(str_repeat("\x71", 32), 'AES-256-CBC'),
        );
    }

    /** @param  resource  $socket */
    private function send($socket, string $message): void
    {
        $line = $message."\n";
        if (@fwrite($socket, $line) !== strlen($line)) {
            throw new RuntimeException('Could not write recovery test synchronization signal.');
        }
    }

    /** @param  resource  $socket */
    private function receive($socket): string
    {
        $line = fgets($socket);
        if ($line === false) {
            throw new RuntimeException('Recovery test synchronization channel closed or timed out.');
        }

        return rtrim($line, "\r\n");
    }
}
