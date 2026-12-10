<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $legacy = Schema::hasColumn('users', 'branch_access_restricted');

        if (! Schema::hasColumn('users', 'branch_access_mode')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('branch_access_mode', 16)->default('all');
            });
        }

        if (! Schema::hasTable('branch_user')) {
            Schema::create('branch_user', function (Blueprint $table) {
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignUlid('branch_id')->constrained()->restrictOnDelete();
                $table->timestamps();
                $table->primary(['user_id', 'branch_id']);
                $table->index(['branch_id', 'user_id']);
            });
        } else {
            // The deployed web schema already has this pivot, without timestamps.
            foreach (['created_at', 'updated_at'] as $column) {
                if (! Schema::hasColumn('branch_user', $column)) {
                    Schema::table('branch_user', function (Blueprint $table) use ($column) {
                        $table->timestamp($column)->nullable();
                    });
                }
            }
        }

        if ($legacy) {
            // Preserve restrictions even when a user has no assigned branches.
            // Never change an existing restricted mode back to pharmacy-wide.
            DB::table('users')->where('branch_access_restricted', true)
                ->update(['branch_access_mode' => 'assigned']);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'branch_access_restricted')) {
            throw new RuntimeException('Legacy branch assignments must be preserved; use an approved recovery plan.');
        }

        Schema::dropIfExists('branch_user');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('branch_access_mode'));
    }
};
