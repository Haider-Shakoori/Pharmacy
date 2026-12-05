<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('hosted_rollout_approvals', function (Blueprint $table): void {
            $table->ulid('publication_id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('subscription_id')->unique();
            $table->unsignedInteger('revision');
            $table->char('review_digest', 64);
            $table->char('plan_digest', 64);
            $table->ulid('approval_reference_id')->unique();
            $table->ulid('authority_reference_id');
            $table->unsignedBigInteger('approved_at_epoch');
            $table->unsignedBigInteger('expires_at_epoch');
        });
    }

    public function down(): void
    {
        $builder = Schema::connection($this->getConnection());
        if (! $builder->hasTable('hosted_rollout_approvals')) {
            return;
        }
        if ($builder->getConnection()->table('hosted_rollout_approvals')->exists()) {
            throw new LogicException('Populated rollout approval history must be preserved.');
        }

        $builder->drop('hosted_rollout_approvals');
    }
};
