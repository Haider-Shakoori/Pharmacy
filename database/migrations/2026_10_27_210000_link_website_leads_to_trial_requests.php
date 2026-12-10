<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trial_requests', function (Blueprint $table): void {
            $table->foreignUlid('website_lead_id')->nullable()->unique()->constrained('website_leads')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('trial_requests', fn (Blueprint $table) => $table->dropConstrainedForeignId('website_lead_id'));
    }
};
