<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('hosted_entitlement_successors', function (Blueprint $table): void {
            $table->ulid('publication_id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('subscription_id');
            $table->unsignedInteger('prior_revision');
            $table->unsignedInteger('revision');
            $table->char('prior_digest', 64);
            $table->char('review_digest', 64);
            $table->char('plan_digest', 64);
            $table->char('quota_digest', 64);
            $table->text('policy_document');
            $table->ulid('approved_by');
            $table->unsignedBigInteger('approved_at_epoch');
            $table->unsignedBigInteger('expires_at_epoch');
            $table->ulid('released_by')->nullable();
            $table->unsignedBigInteger('released_at_epoch')->nullable();
            $table->unique(['subscription_id', 'revision']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('central');
        if ($schema->hasTable('hosted_entitlement_successors')
            && $schema->getConnection()->table('hosted_entitlement_successors')->exists()) {
            throw new LogicException('Populated entitlement release evidence must be preserved.');
        }
        $schema->dropIfExists('hosted_entitlement_successors');
    }
};
