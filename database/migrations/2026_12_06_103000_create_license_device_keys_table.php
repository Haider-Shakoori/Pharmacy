<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('license_device_keys', function (Blueprint $table): void {
            $table->ulid('activation_id')->primary();
            $table->string('algorithm', 32);
            $table->char('fingerprint', 64);
            $table->text('public_key');
            $table->unsignedBigInteger('registered_at_epoch');
            $table->foreign('activation_id')->references('id')->on('license_activations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('central');
        if (! $schema->hasTable('license_device_keys')) {
            return;
        }
        if ($schema->getConnection()->table('license_device_keys')->exists()) {
            throw new LogicException('Registered device keys must be preserved.');
        }
        $schema->drop('license_device_keys');
    }
};
