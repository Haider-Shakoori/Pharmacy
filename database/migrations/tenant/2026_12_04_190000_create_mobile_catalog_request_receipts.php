<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_catalog_request_receipts', function (Blueprint $table) {
            $table->uuid('idempotency_key')->primary();
            $table->unsignedBigInteger('actor_id');
            $table->string('payload_hash', 64);
            $table->string('brand_key', 64)->unique();
            $table->ulid('medicine_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_catalog_request_receipts');
    }
};
