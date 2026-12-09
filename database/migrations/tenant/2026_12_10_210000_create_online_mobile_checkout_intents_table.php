<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('online_mobile_checkout_intents', function (Blueprint $table): void {
            $table->string('idempotency_key', 36)->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('activation_id', 64);
            $table->string('branch_id', 26);
            $table->string('stock_location_id', 26);
            $table->string('fingerprint', 64)->nullable();
            $table->string('state', 16);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Cancellation tombstones are financial idempotency evidence.
        // A rollback must never reauthorize a delayed checkout.
        if (DB::table('online_mobile_checkout_intents')->exists()) {
            throw new RuntimeException('Reconcile and archive online checkout intents before removing the ledger.');
        }

        Schema::dropIfExists('online_mobile_checkout_intents');
    }
};
