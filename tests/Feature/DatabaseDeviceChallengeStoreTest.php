<?php

namespace Tests\Feature;

use App\Services\Licensing\DatabaseDeviceChallengeStore;
use App\Services\Licensing\DeviceKeyChallenge;
use App\Services\Licensing\DeviceKeyProofVerifier;
use App\Services\Licensing\DeviceProofContext;
use App\Services\Licensing\DevicePublicKey;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseDeviceChallengeStoreTest extends TestCase
{
    private const NOW = 1_796_467_200;

    private Connection $central;

    private DatabaseDeviceChallengeStore $store;

    private ?string $file = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->central = $this->newConnection();
        $this->store = new DatabaseDeviceChallengeStore($this->central, 'central');
        $this->migrate($this->central);
    }

    protected function tearDown(): void
    {
        $this->central->disconnect();
        if ($this->file !== null) {
            unlink($this->file);
        }

        parent::tearDown();
    }

    public function test_signature_and_record_allow_only_one_committed_consumption(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'device-proof-sqlite-');
        self::assertNotFalse($file);
        $this->file = $file;
        $first = $this->newConnection(database: $file);
        $second = $this->newConnection(database: $file);
        $this->migrate($first);

        try {
            [$challenge, $key, $signature] = $this->fixture();
            $writer = new DatabaseDeviceChallengeStore($first, 'central');
            $other = new DatabaseDeviceChallengeStore($second, 'central');
            $writer->recordIssued($challenge, self::NOW);
            $verifier = new DeviceKeyProofVerifier($writer);

            self::assertTrue($first->transaction(fn () => $verifier->verifyAndConsume(
                $challenge, $challenge->context, $key, $signature, self::NOW + 1,
            )));
            self::assertFalse($second->transaction(fn () => $other->consumeIfActive($challenge, self::NOW + 2)));
            self::assertSame(self::NOW + 1, $first->table($writer::TABLE)->value('consumed_at'));
        } finally {
            $first->disconnect();
            $second->disconnect();
        }
    }

    public function test_outer_rollback_restores_unconsumed_state(): void
    {
        [$challenge] = $this->fixture();
        $this->store->recordIssued($challenge, self::NOW);
        try {
            $this->central->transaction(function () use ($challenge): void {
                self::assertTrue($this->store->consumeIfActive($challenge, self::NOW + 1));

                throw new RuntimeException('Synthetic protected write failure.');
            });
            self::fail('The fixture transaction should roll back.');
        } catch (RuntimeException $exception) {
            self::assertSame('Synthetic protected write failure.', $exception->getMessage());
        }

        self::assertNull($this->central->table($this->store::TABLE)->value('consumed_at'));
        self::assertTrue($this->central->transaction(fn () => $this->store->consumeIfActive($challenge, self::NOW + 2)));
    }

    public function test_row_stores_only_digests_and_expiry_pruning_is_bounded(): void
    {
        [$first] = $this->fixture(ttl: 2);
        [$second] = $this->fixture(ttl: 3);
        [$current] = $this->fixture(ttl: 180);
        foreach ([$first, $second, $current] as $challenge) {
            $this->store->recordIssued($challenge, self::NOW);
        }

        $row = (array) $this->central->table($this->store::TABLE)->first();
        self::assertSame(['challenge_hash', 'context_hash', 'issued_at', 'expires_at', 'consumed_at'], array_keys($row));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $row['challenge_hash']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $row['context_hash']);
        self::assertFalse($this->central->transaction(fn () => $this->store->consumeIfActive($first, $first->expiresAt)));
        self::assertSame(1, $this->store->pruneExpired(self::NOW + 3, 1));
        self::assertSame(2, $this->central->table($this->store::TABLE)->count());
        self::assertSame(1, $this->store->pruneExpired(self::NOW + 3));
        self::assertSame($current->expiresAt, $this->central->table($this->store::TABLE)->value('expires_at'));
    }

    public function test_consume_requires_a_central_transaction(): void
    {
        [$challenge] = $this->fixture();

        $this->expectException(LogicException::class);

        $this->store->consumeIfActive($challenge, self::NOW);
    }

    public function test_store_rejects_tenant_connection(): void
    {
        $tenant = $this->newConnection('tenant');

        try {
            $this->expectException(LogicException::class);

            new DatabaseDeviceChallengeStore($tenant, 'central');
        } finally {
            $tenant->disconnect();
        }
    }

    private function newConnection(string $name = 'central', string $database = ':memory:'): Connection
    {
        $manager = new Manager;
        $manager->addConnection(['driver' => 'sqlite', 'database' => $database], $name);

        return $manager->getConnection($name);
    }

    private function migrate(Connection $central): void
    {
        $previous = Schema::getFacadeApplication();
        $isolated = new Container;
        $isolated->instance('db.schema', $central->getSchemaBuilder());
        Schema::clearResolvedInstance('db.schema');
        Schema::setFacadeApplication($isolated);
        try {
            $migration = require __DIR__.'/../../database/migrations/2026_12_05_160000_create_license_device_challenges_table.php';
            $migration->up();
        } finally {
            Schema::clearResolvedInstance('db.schema');
            Schema::setFacadeApplication($previous);
        }
    }

    private function fixture(int $ttl = 90): array
    {
        $pair = sodium_crypto_sign_keypair();
        $key = DevicePublicKey::ed25519(sodium_crypto_sign_publickey($pair));
        $context = new DeviceProofContext('refresh_entitlement', 'tenant-fixture', 'activation-fixture', 'device-fixture', 'windows');
        $challenge = DeviceKeyChallenge::issue($context, $key, self::NOW, $ttl);

        return [$challenge, $key, sodium_crypto_sign_detached($challenge->signingPayload(), sodium_crypto_sign_secretkey($pair))];
    }
}
