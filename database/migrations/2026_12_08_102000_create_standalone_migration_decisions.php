<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('standalone_migration_decisions', function (Blueprint $table): void {
            $table->bigIncrements('sequence');
            $table->char('challenge_hash', 64)->unique();
            $table->ulid('tenant_id');
            $table->ulid('subscription_id');
            $table->ulid('activation_id');
            $table->uuid('device_id');
            $table->uuid('database_id');
            $table->unsignedInteger('license_version');
            $table->unsignedInteger('prior_revision');
            $table->char('key_fingerprint', 64);
            $table->char('backup_digest', 64);
            $table->char('source_digest', 64);
            $table->char('scope_digest', 64);
            $table->unsignedBigInteger('issued_at_epoch');
            $table->unsignedBigInteger('expires_at_epoch');
            $table->unsignedBigInteger('superseded_at_epoch')->nullable();
            $table->unsignedBigInteger('consumed_at_epoch')->nullable();
            $table->boolean('consented')->nullable();
            $table->char('receipt_digest', 64)->nullable();
            $table->index(['activation_id', 'sequence'], 'standalone_migration_activation_seq');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('central');
        if ($schema->hasTable('standalone_migration_decisions')
            && $schema->getConnection()->table('standalone_migration_decisions')->exists()) {
            throw new LogicException('Migration decision history must be preserved.');
        }
        $schema->dropIfExists('standalone_migration_decisions');
    }
};
