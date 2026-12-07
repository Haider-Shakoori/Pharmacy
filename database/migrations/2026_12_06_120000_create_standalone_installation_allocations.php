<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('standalone_installation_allocations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('subscription_id');
            $table->uuid('device_id');
            $table->unsignedInteger('max_active_users');
            $table->unsignedInteger('max_branches');
            $table->unsignedInteger('max_lan_terminals');
            $table->ulid('platform_admin_id')->nullable();
            $table->unsignedBigInteger('reserved_at_epoch');
            $table->char('activation_key_hash', 64)->nullable()->unique();
            $table->unsignedInteger('activation_key_version')->default(0);
            $table->ulid('activation_id')->nullable()->unique();
            $table->unsignedBigInteger('consumed_at_epoch')->nullable();
            $table->foreign('activation_id')->references('id')->on('license_activations')->restrictOnDelete();
            $table->unique(['subscription_id', 'device_id'], 'standalone_allocation_device_unique');
            $table->foreign('subscription_id')->references('id')->on('subscriptions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('central');
        if ($schema->getConnection()->table('standalone_installation_allocations')->exists()) {
            throw new LogicException('Preserve standalone installation allocations.');
        }
        $schema->drop('standalone_installation_allocations');
    }
};
