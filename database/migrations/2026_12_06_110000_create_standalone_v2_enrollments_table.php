<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('standalone_v2_enrollments', function (Blueprint $table): void {
            $table->ulid('activation_id')->primary();
            $table->ulid('grant_id')->unique();
            $table->char('scope_sha256', 64);
            $table->unsignedBigInteger('created_at_epoch');
            $table->uuid('database_id')->nullable();
            $table->unsignedBigInteger('confirmed_at_epoch')->nullable();
            $table->foreign('activation_id')->references('id')->on('license_activations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('central');
        if (! $schema->hasTable('standalone_v2_enrollments')) {
            return;
        }
        if ($schema->getConnection()->table('standalone_v2_enrollments')->exists()) {
            throw new LogicException('Standalone enrollment history must be preserved.');
        }
        $schema->drop('standalone_v2_enrollments');
    }
};
