<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_returns', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignUlid('purchase_invoice_id')->nullable()->constrained('purchase_invoices')->nullOnDelete();
            $table->foreignUlid('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->string('return_number')->unique();
            $table->date('return_date');
            $table->string('status')->default('posted');
            $table->string('reason', 500);
            $table->text('notes')->nullable();
            $table->decimal('total_cost', 20, 4)->default(0);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['supplier_id', 'return_date']);
        });
        Schema::create('supplier_return_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('supplier_return_id')->constrained('supplier_returns')->cascadeOnDelete();
            $table->foreignUlid('product_batch_id')->constrained('product_batches')->restrictOnDelete();
            $table->foreignUlid('medicine_id')->constrained('medicines')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_cost', 20, 4);
            $table->decimal('total_cost', 20, 4);
            $table->string('reason', 500)->nullable();
            $table->timestamps();
            $table->index(['supplier_return_id', 'product_batch_id']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('supplier_returns') && Schema::getConnection()->table('supplier_returns')->exists()) {
            throw new LogicException('Existing supplier return records must be preserved.');
        }
        Schema::dropIfExists('supplier_return_lines');
        Schema::dropIfExists('supplier_returns');
    }
};
