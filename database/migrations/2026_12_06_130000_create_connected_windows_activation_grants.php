<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('connected_windows_activation_grants', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('license_id');
            $table->unsignedInteger('license_version');
            $table->unsignedInteger('entitlement_version');
            $table->uuid('device_id');
            $table->char('device_key_fingerprint', 64);
            $table->ulid('platform_admin_id');
            $table->char('activation_key_hash', 64)->unique('connected_grant_hash_unique');
            $table->unsignedInteger('activation_key_version');
            $table->unsignedBigInteger('issued_at_epoch');
            $table->unsignedBigInteger('expires_at_epoch');
            $table->unsignedBigInteger('invalidated_at_epoch')->nullable();
            $table->unsignedBigInteger('consumed_at_epoch')->nullable();
            $table->ulid('activation_id')->nullable()->unique('connected_grant_activation_unique');
            $table->unique(['license_id', 'device_id', 'activation_key_version'], 'connected_grant_device_version_unique');
            $table->foreign('license_id', 'connected_grant_license_fk')->references('id')->on('licenses')->restrictOnDelete();
            $table->foreign('activation_id', 'connected_grant_activation_fk')->references('id')->on('license_activations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('central');
        if ($schema->getConnection()->table('connected_windows_activation_grants')->exists()) {
            throw new LogicException('Preserve connected Windows activation grant audit history.');
        }
        $schema->drop('connected_windows_activation_grants');
    }
};
