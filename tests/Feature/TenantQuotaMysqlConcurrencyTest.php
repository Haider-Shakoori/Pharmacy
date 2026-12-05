<?php

namespace Tests\Feature;

use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use App\Services\Subscriptions\TenantQuotaGuard;
use App\Services\Subscriptions\TenantQuotaResource;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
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

    public function test_innodb_serializes_two_connections_competing_for_the_last_user_slot(): void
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
