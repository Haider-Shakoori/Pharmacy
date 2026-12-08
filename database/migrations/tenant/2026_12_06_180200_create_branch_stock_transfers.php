<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_transfer_sequences', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedBigInteger('last_sequence')->default(0);
        });
        DB::table('branch_transfer_sequences')->insert(['id' => 1, 'last_sequence' => 0]);
        Schema::create('branch_stock_transfers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('source_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->foreignUlid('destination_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->string('status', 24)->index();
            $table->unsignedBigInteger('change_sequence')->nullable()->unique();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('notes', 1000)->nullable();
            $table->timestamps();
        });
        Schema::create('branch_stock_transfer_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('branch_stock_transfer_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('source_batch_id')->constrained('product_batches')->restrictOnDelete();
            $table->foreignUlid('destination_batch_id')->nullable()->constrained('product_batches')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('received_quantity', 18, 4)->default(0);
            $table->json('batch_snapshot')->nullable();
            $table->unique(['branch_stock_transfer_id', 'source_batch_id'], 'transfer_unique_source_batch');
            $table->timestamps();
        });
        Schema::create('branch_stock_transfer_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('branch_stock_transfer_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 20);
            $table->string('idempotency_key', 100)->unique();
            $table->string('request_hash', 64);
            $table->json('payload');
            $table->timestamps();
        });
        $permissions = [
            'transfers.request' => 'Request branch stock transfers',
            'transfers.approve' => 'Approve or cancel branch stock transfers',
            'transfers.dispatch' => 'Dispatch branch stock transfers',
            'transfers.receive' => 'Receive branch stock transfers',
        ];
        foreach ($permissions as $code => $name) {
            $id = DB::table('permissions')->where('code', $code)->value('id');
            if ($id === null) {
                $id = DB::table('permissions')->insertGetId(['code' => $code, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach (DB::table('roles')->whereIn('code', ['owner', 'administrator'])->pluck('id') as $role) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $id, 'role_id' => $role]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_stock_transfer_events');
        Schema::dropIfExists('branch_stock_transfer_lines');
        Schema::dropIfExists('branch_stock_transfers');
        Schema::dropIfExists('branch_transfer_sequences');
        DB::table('permissions')->whereIn('code', ['transfers.request', 'transfers.approve', 'transfers.dispatch', 'transfers.receive'])->delete();
    }
};
