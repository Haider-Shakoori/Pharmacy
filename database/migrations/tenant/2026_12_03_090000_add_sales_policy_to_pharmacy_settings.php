<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pharmacy_settings', function (Blueprint $table) {
            $table->json('sales_policy')->nullable()->after('inventory_policy');
        });
    }

    public function down(): void
    {
        Schema::table('pharmacy_settings', function (Blueprint $table) {
            $table->dropColumn('sales_policy');
        });
    }
};
