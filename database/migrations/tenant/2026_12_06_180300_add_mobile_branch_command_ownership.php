<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            // Historical tenant-wide orders stay unassigned; never infer ownership.
            $table->foreignUlid('stock_location_id')->nullable()->constrained('stock_locations')->restrictOnDelete();
        });

        Schema::create('mobile_branch_command_receipts', function (Blueprint $table): void {
            $table->uuid('idempotency_key')->primary();
            $table->unsignedBigInteger('actor_id');
            $table->ulid('stock_location_id');
            $table->string('event_type', 100);
            $table->string('payload_hash', 64);
            $table->string('server_id', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_branch_command_receipts');
        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('stock_location_id');
        });
    }
};
