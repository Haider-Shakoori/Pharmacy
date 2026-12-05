<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->json('entitlement_template')->nullable();
        });

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->json('entitlement_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('entitlement_snapshot');
        });

        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn('entitlement_template');
        });
    }
};
