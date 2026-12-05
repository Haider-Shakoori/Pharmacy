<?php

namespace Tests\Feature;

use App\Services\Subscriptions\HostedTenantFenceReceipt;
use App\Services\Subscriptions\HostedTenantWriteHoldRehearsal;
use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Services\Subscriptions\TenantQuotaResource;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class TenantQuotaMysqlConcurrencyTest extends TestCase
{
    /** This exact target is a disposable, loopback GitHub Actions fixture. */
    private const CONFIG = [
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => 33306,
        'database' => 'darmaltoon_quota_test',
        'username' => 'darmaltoon_quota_runner',
        'password' => 'disposable-quota-fixture-only',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ];

    private const TENANT = '01J00000000000000000000001';

    private const PUBLICATION = '01J00000000000000000000002';

    public function test_innodb_serializes_competing_quota_writes_and_a_rollout_hold(): void
    {
        if (getenv('DARMALTOON_MYSQL_QUOTA_TEST') !== '1') {
            self::markTestSkipped('Requires the dedicated disposable loopback MySQL quota fixture.');
        }

        self::assertTrue(function_exists('pcntl_fork'), 'The selected MySQL test requires pcntl.');
        self::assertContains('mysql', \PDO::getAvailableDrivers(), 'The selected MySQL test requires pdo_mysql.');

        $fixture = $this->connection();
        try {
            $identity = $fixture->selectOne('SELECT DATABASE() AS db_name, CURRENT_USER() AS db_user');
            self::assertSame(self::CONFIG['database'], $identity->db_name);
            self::assertStringStartsWith(self::CONFIG['username'].'@', $identity->db_user);
            self::assertSame([], $fixture->select('SHOW TABLES'), 'Refusing a nonempty fixture schema; use a fresh disposable service.');
            $this->initialize($fixture);
        } finally {
            // Never carry a connected PDO handle across fork.
            $fixture->disconnect();
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$parentSocket, $childSocket] = $pair;
        stream_set_timeout($parentSocket, 15);
        stream_set_timeout($childSocket, 15);

        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            fclose($parentSocket);

            exit($this->compete($childSocket));
        }

        fclose($childSocket);
        $winner = $this->connection();
        try {
            $winner->beginTransaction();
            $this->addActiveUser($winner, 'first-connection');
            $this->send($parentSocket, 'start');
            self::assertSame('lock_wait', $this->receive($parentSocket));

            $winner->commit();
            $this->send($parentSocket, 'retry');
            self::assertSame('at_capacity', $this->receive($parentSocket));

            self::assertSame(2, $winner->table('users')->where('is_active', true)->count());
            self::assertSame(['owner', 'first-connection'], $winner->table('users')->orderBy('id')->pluck('label')->all());
        } finally {
            try {
                if ($winner->transactionLevel() > 0) {
                    $winner->rollBack();
                }
            } finally {
                $winner->disconnect();
                fclose($parentSocket);
                pcntl_waitpid($pid, $status);
            }
        }

        self::assertTrue(pcntl_wifexited($status));
        self::assertSame(0, pcntl_wexitstatus($status));

        $this->assertHoldSerializesWithAnInFlightWrite();
    }

    private function assertHoldSerializesWithAnInFlightWrite(): void
    {
        $fixture = $this->connection();
        $now = new DateTimeImmutable('2026-12-05T12:00:00Z');
        $receipt = new HostedTenantFenceReceipt(self::PUBLICATION, 1, 1, str_repeat('a', 64));
        try {
            $fixture->statement('CREATE TABLE tenant_entitlement_rollout_fences (id TINYINT UNSIGNED PRIMARY KEY, tenant_id CHAR(26), publication_id CHAR(26), epoch INT UNSIGNED, central_epoch INT UNSIGNED, subscription_id CHAR(26), revision INT UNSIGNED, review_digest CHAR(64), quota_digest CHAR(64), plan_digest CHAR(64), approved_utc VARCHAR(24), expires_utc VARCHAR(24)) ENGINE=InnoDB');
            $fixture->statement('CREATE TABLE tenant_entitlement_rehearsal_holds (id TINYINT UNSIGNED PRIMARY KEY, tenant_id CHAR(26), publication_id CHAR(26), plan_digest CHAR(64)) ENGINE=InnoDB');
            $fixture->statement('CREATE TABLE tenant_entitlement_publication_receipts (publication_id CHAR(26) PRIMARY KEY, tenant_id CHAR(26), subscription_id CHAR(26), revision INT UNSIGNED, review_digest CHAR(64), observed_state VARCHAR(12), confirmation_id CHAR(26) NULL, quota_document TEXT) ENGINE=InnoDB');
            // The preceding quota race used an active policy. This independent
            // initial-publication scenario starts with a legacy-null fixture.
            $fixture->table(TenantQuotaGuard::TABLE)->where('id', 1)->update(['active_quota_policy' => null]);
            $scope = [
                'tenant_id' => self::TENANT, 'publication_id' => self::PUBLICATION,
                'subscription_id' => '01J00000000000000000000003', 'revision' => 1, 'review_digest' => str_repeat('b', 64),
            ];
            $fixture->table('tenant_entitlement_publication_receipts')->insert($scope + [
                'observed_state' => 'shadow', 'confirmation_id' => null, 'quota_document' => '{}',
            ]);
            $fixture->table('tenant_entitlement_rollout_fences')->insert($scope + [
                'id' => 1, 'quota_digest' => hash('sha256', '{}'),
                'epoch' => 1, 'central_epoch' => 1, 'plan_digest' => $receipt->planDigest,
                'approved_utc' => $now->format('U.u'), 'expires_utc' => $now->modify('+15 minutes')->format('U.u'),
            ]);
        } finally {
            $fixture->disconnect();
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$parentSocket, $childSocket] = $pair;
        stream_set_timeout($parentSocket, 15);
        stream_set_timeout($childSocket, 15);
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            fclose($parentSocket);

            exit($this->establishHoldAfterLock($childSocket, $receipt, $now));
        }

        fclose($childSocket);
        [$writeGuard, $writer] = $this->rehearsal();
        try {
            $writeGuard->write(function (Connection $db) use ($parentSocket): void {
                $db->table('users')->insert(['label' => 'in-flight', 'is_active' => false]);
                $this->send($parentSocket, 'try_hold');
                self::assertSame('hold_lock_wait', $this->receive($parentSocket));
            });
            $this->send($parentSocket, 'retry_hold');
            self::assertSame('hold_committed', $this->receive($parentSocket));
            try {
                $writeGuard->write(fn () => self::fail('A protected write callback ran under a committed hold.'));
                self::fail('The protected write must reject a committed hold.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('while the rollout is held', $exception->getMessage());
            }

            self::assertSame(1, $writer->table('users')->where('label', 'in-flight')->count());
            self::assertSame(1, $writer->table(HostedTenantWriteHoldRehearsal::TABLE)->count());
        } finally {
            $writer->disconnect();
            fclose($parentSocket);
            pcntl_waitpid($pid, $status);
        }

        self::assertTrue(pcntl_wifexited($status));
        self::assertSame(0, pcntl_wexitstatus($status));
    }

    /** @param  resource  $socket */
    private function establishHoldAfterLock($socket, HostedTenantFenceReceipt $receipt, DateTimeImmutable $now): int
    {
        [$guard, $db] = $this->rehearsal();
        try {
            if ($this->receive($socket) !== 'try_hold') {
                throw new RuntimeException('Missing hold synchronization signal.');
            }

            $db->statement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $guard->hold($receipt, $now);
                throw new RuntimeException('The hold committed while a protected write was in flight.');
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) {
                    throw $exception;
                }
            }
            $this->send($socket, 'hold_lock_wait');

            if ($this->receive($socket) !== 'retry_hold') {
                throw new RuntimeException('Missing retry signal.');
            }
            $guard->hold($receipt, $now);
            $this->send($socket, 'hold_committed');

            return 0;
        } catch (Throwable $exception) {
            try {
                $this->send($socket, 'child_error:'.$exception::class);
            } catch (RuntimeException) {
                // The parent may have already closed its socket.
            }

            return 1;
        } finally {
            $db->disconnect();
            fclose($socket);
        }
    }

    /** @return array{HostedTenantWriteHoldRehearsal, Connection} */
    private function rehearsal(): array
    {
        $database = new Manager;
        $database->addConnection(self::CONFIG, TenantQuotaGuard::CONNECTION);
        $context = $this->createStub(TenantContext::class);
        $context->method('has')->willReturn(true);
        $context->method('id')->willReturn(self::TENANT);

        return [
            new HostedTenantWriteHoldRehearsal($context, $database->getDatabaseManager()),
            $database->getConnection(TenantQuotaGuard::CONNECTION),
        ];
    }

    private function connection(): Connection
    {
        $database = new Manager;
        $database->addConnection(self::CONFIG, TenantQuotaGuard::CONNECTION);

        return $database->getConnection(TenantQuotaGuard::CONNECTION);
    }

    private function initialize(Connection $fixture): void
    {
        $fixture->statement('CREATE TABLE users (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, label VARCHAR(64) NOT NULL, is_active TINYINT(1) NOT NULL) ENGINE=InnoDB');
        $fixture->statement('CREATE TABLE tenant_quota_state (id TINYINT UNSIGNED PRIMARY KEY, active_quota_policy JSON NULL) ENGINE=InnoDB');
        $fixture->table('users')->insert(['label' => 'owner', 'is_active' => true]);
        $fixture->table('tenant_quota_state')->insert([
            'id' => 1,
            'active_quota_policy' => json_encode([
                'schema_version' => 1,
                'entitlement_version' => 1,
                'max_active_users' => 2,
                'max_branches' => 1,
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    private function addActiveUser(Connection $connection, string $label): int
    {
        return (new TenantQuotaGuard)->create(
            $connection,
            TenantQuotaResource::User,
            true,
            fn (Connection $db): int => (int) $db->table('users')->insertGetId(['label' => $label, 'is_active' => true]),
        );
    }

    /** @param  resource  $socket */
    private function compete($socket): int
    {
        $contender = $this->connection();
        try {
            if ($this->receive($socket) !== 'start') {
                throw new RuntimeException('Missing start signal.');
            }

            $contender->statement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $contender->transaction(fn () => $this->addActiveUser($contender, 'second-connection'));
                throw new RuntimeException('Contender wrote before lock release.');
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) {
                    throw $exception;
                }
            }
            $this->send($socket, 'lock_wait');

            if ($this->receive($socket) !== 'retry') {
                throw new RuntimeException('Missing retry signal.');
            }

            try {
                $contender->transaction(fn () => $this->addActiveUser($contender, 'second-connection'));
                throw new RuntimeException('Contender wrote above capacity.');
            } catch (TenantQuotaCapacityExceeded) {
                $this->send($socket, 'at_capacity');
            }

            return 0;
        } catch (Throwable $exception) {
            // Return a type only; never print a DSN or a database error payload.
            try {
                $this->send($socket, 'child_error:'.$exception::class);
            } catch (RuntimeException) {
                // The parent may have already closed its socket.
            }

            return 1;
        } finally {
            $contender->disconnect();
            fclose($socket);
        }
    }

    /** @param  resource  $socket */
    private function send($socket, string $message): void
    {
        $line = $message."\n";
        if (@fwrite($socket, $line) !== strlen($line)) {
            throw new RuntimeException('Could not write MySQL test synchronization signal.');
        }
    }

    /** @param  resource  $socket */
    private function receive($socket): string
    {
        $line = fgets($socket);
        if ($line === false) {
            throw new RuntimeException('MySQL test synchronization channel closed or timed out.');
        }

        return rtrim($line, "\r\n");
    }
}
