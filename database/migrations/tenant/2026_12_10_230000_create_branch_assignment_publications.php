<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_assignment_publications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('published_by');
            $table->unsignedBigInteger('prepared_by');
            $table->string('before_mode', 16);
            $table->json('before_branch_ids');
            $table->string('after_mode', 16);
            $table->json('after_branch_ids');
            $table->string('draft_digest', 64);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('branch_assignment_publications')->exists()) {
            throw new RuntimeException('Preserve branch assignment publication audit history.');
        }

        Schema::dropIfExists('branch_assignment_publications');
    }
};
