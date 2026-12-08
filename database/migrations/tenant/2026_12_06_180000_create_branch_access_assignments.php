<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'branch_access_mode')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('branch_access_mode', 16)->default('all');
            });
        }

        if (! Schema::hasTable('branch_user')) {
            Schema::create('branch_user', function (Blueprint $table): void {
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignUlid('branch_id')->constrained()->restrictOnDelete();
                $table->timestamps();
                $table->primary(['user_id', 'branch_id']);
                $table->index(['branch_id', 'user_id']);
            });
        } elseif (! Schema::hasColumn('branch_user', 'created_at')) {
            Schema::table('branch_user', function (Blueprint $table): void {
                $table->timestamps();
            });
        }

        // Production may already have the later web migration recorded.
        // Never expand an existing restricted assignment on upgrade.
        if (Schema::hasColumn('users', 'branch_access_restricted')) {
            DB::table('users')->where('branch_access_restricted', true)->where('branch_access_mode', 'all')->update(['branch_access_mode' => 'assigned']);
        }
    }

    public function down(): void
    {
        // Shared with the deployed web branch migration. Preserve assignments.
    }
};
