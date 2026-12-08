<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('native_csv_import_receipts', function (Blueprint $table) {
            $table->uuid('idempotency_key')->primary();
            $table->unsignedBigInteger('actor_id');
            $table->ulid('location_id')->nullable();
            $table->string('kind', 20);
            $table->string('payload_hash', 64);
            $table->json('result');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('native_csv_import_receipts');
    }
};
