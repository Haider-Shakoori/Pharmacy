<?php

use App\Services\Licensing\DesktopRecoveryAuthorityRehearsal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create(DesktopRecoveryAuthorityRehearsal::TABLE, function (Blueprint $table): void {
            $table->ulid('activation_id');
            $table->ulid('license_id');
            $table->ulid('subscription_id');
            $table->ulid('tenant_id');
            $table->ulid('authority_reference_id');
            $table->char('review_digest', 64);
            $table->unsignedBigInteger('authority_revision');
            $table->unsignedBigInteger('denial_revision');
            $table->unsignedBigInteger('recorded_at_epoch');
            $table->unsignedBigInteger('expires_at_epoch');
            $table->text('encrypted_proof');
            $table->primary(['activation_id', 'authority_revision'], 'desktop_recovery_revision_pk');
            $table->unique(['activation_id', 'denial_revision'], 'desktop_recovery_denial_once');
        });
    }

    public function down(): void
    {
        $builder = Schema::connection($this->getConnection());
        if (! $builder->hasTable(DesktopRecoveryAuthorityRehearsal::TABLE)) {
            return;
        }
        if ($builder->getConnection()->table(DesktopRecoveryAuthorityRehearsal::TABLE)->exists()) {
            throw new LogicException('Recorded desktop recovery evidence must be preserved.');
        }

        $builder->drop(DesktopRecoveryAuthorityRehearsal::TABLE);
    }
};
