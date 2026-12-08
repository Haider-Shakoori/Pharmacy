<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('held_pos_invoices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('cashier_id');
            $table->string('stock_location_id', 26);
            $table->json('payload');
            $table->unsignedInteger('version')->default(1);
            $table->string('completed_sale_id', 26)->nullable();
            $table->timestamps();
            $table->index(['cashier_id', 'completed_sale_id', 'updated_at'], 'held_pos_cashier_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_pos_invoices');
    }
};
