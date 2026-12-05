<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('license_device_challenges', function (Blueprint $table): void {
            $table->char('challenge_hash', 64)->primary();
            $table->char('context_hash', 64);
            $table->unsignedBigInteger('issued_at');
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('consumed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('license_device_challenges');
    }
};
