<?php

use App\Services\Licensing\DesktopDenialAuthorityRehearsal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create(DesktopDenialAuthorityRehearsal::TABLE, function (Blueprint $table): void {
            $table->ulid('activation_id');
            $table->ulid('license_id');
            $table->ulid('subscription_id');
            $table->ulid('tenant_id');
            $table->string('device_id', 128);
            $table->unsignedInteger('license_version');
            $table->char('lease_sha256', 64);
            $table->string('reason', 32);
            $table->unsignedBigInteger('authority_revision');
            $table->unsignedBigInteger('recorded_at_epoch');
            $table->primary(['activation_id', 'authority_revision'], 'desktop_denial_revision_pk');
            $table->unique(['activation_id', 'lease_sha256', 'reason'], 'desktop_denial_exact_event');
        });
    }

    public function down(): void
    {
        $builder = Schema::connection($this->getConnection());
        if (! $builder->hasTable(DesktopDenialAuthorityRehearsal::TABLE)) {
            return;
        }
        if ($builder->getConnection()->table(DesktopDenialAuthorityRehearsal::TABLE)->exists()) {
            throw new LogicException('Recorded desktop denial evidence must be preserved.');
        }

        $builder->drop(DesktopDenialAuthorityRehearsal::TABLE);
    }
};
