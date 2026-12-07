<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desktop_batch_import_approvals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->uuid('request_key')->unique();
            $table->uuid('database_instance_id');
            $table->uuid('local_batch_id');
            $table->string('server_batch_id', 26);
            $table->string('branch_id', 26);
            $table->string('stock_location_id', 26);
            $table->unsignedBigInteger('user_id');
            $table->string('activation_id', 36);
            $table->string('device_id', 128);
            $table->string('request_sha256', 64);
            $table->json('approved_facts');
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->unique(['database_instance_id', 'local_batch_id'], 'desktop_import_local_unique');
            $table->unique(['database_instance_id', 'server_batch_id'], 'desktop_import_server_unique');
        });
        Schema::create('desktop_batch_import_approval_issuances', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignUlid('approval_id')->constrained('desktop_batch_import_approvals')->restrictOnDelete();
            $table->string('token_sha256', 64)->unique();
            $table->text('signed_token');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desktop_batch_import_approval_issuances');
        Schema::dropIfExists('desktop_batch_import_approvals');
    }
};
