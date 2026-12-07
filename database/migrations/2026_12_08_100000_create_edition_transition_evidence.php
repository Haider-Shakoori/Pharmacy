<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('edition_transition_evidence', function (Blueprint $table): void {
            $table->bigIncrements('sequence');
            $table->ulid('id')->unique();
            $table->ulid('tenant_id');
            $table->ulid('subscription_id');
            $table->unsignedInteger('prior_revision');
            $table->unsignedInteger('proposed_revision');
            $table->char('scope_digest', 64);
            $table->char('source_manifest_digest', 64);
            $table->string('kind', 40);
            $table->char('artifact_digest', 64);
            $table->ulid('evidence_reference');
            $table->ulid('recorded_by');
            $table->boolean('passed');
            $table->unsignedBigInteger('recorded_at_epoch');
            $table->unsignedBigInteger('expires_at_epoch');
            $table->index(['subscription_id', 'scope_digest', 'kind'], 'edition_transition_scope_kind');
            $table->unique('evidence_reference');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('central');
        if ($schema->hasTable('edition_transition_evidence')
            && $schema->getConnection()->table('edition_transition_evidence')->exists()) {
            throw new LogicException('Edition transition evidence must be retained.');
        }
        $schema->dropIfExists('edition_transition_evidence');
    }
};
