<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entitlement_configuration_audits', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            // Keep opaque identifiers after an administrator or target is removed.
            $table->ulid('platform_admin_id')->index();
            $table->string('target_type', 16);
            $table->ulid('target_id');
            $table->unsignedInteger('previous_revision');
            $table->unsignedInteger('new_revision');
            $table->string('previous_edition', 32)->nullable();
            $table->string('new_edition', 32);
            $table->string('reason', 32);
            $table->json('changed_fields');
            $table->timestamps();

            $table->unique(['target_type', 'target_id', 'new_revision'], 'entitlement_config_target_revision_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entitlement_configuration_audits');
    }
};
