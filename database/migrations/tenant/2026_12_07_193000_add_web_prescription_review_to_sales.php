<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->unsignedBigInteger('prescription_reviewed_by')->nullable();
            $table->timestamp('prescription_reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropColumn(['prescription_reviewed_by', 'prescription_reviewed_at']);
        });
    }
};
