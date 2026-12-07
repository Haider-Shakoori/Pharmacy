<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('hosted_entitlement_publication_candidates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('subscription_id');
            $table->unsignedInteger('prior_active_revision');
            $table->unsignedInteger('revision');
            $table->char('review_digest', 64);
            $table->ulid('approval_reference_id');
            $table->string('state', 20);
            $table->json('pending_policy');
            $table->timestamp('requested_at')->useCurrent();
            $table->unique(['tenant_id', 'subscription_id', 'revision'], 'hep_candidate_subject_revision_unique');
        });
    }

    public function down(): void
    {
        // Preserve populated ledger history; this only reverses empty scaffolding.
        $builder = Schema::connection($this->getConnection());
        if (! $builder->hasTable('hosted_entitlement_publication_candidates')) {
            return;
        }
        if ($builder->getConnection()->table('hosted_entitlement_publication_candidates')->exists()) {
            throw new LogicException('A populated hosted entitlement publication queue cannot be dropped.');
        }

        $builder->drop('hosted_entitlement_publication_candidates');
    }
};
