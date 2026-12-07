<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('edition_transition_customer_decisions', function (Blueprint $table): void {
            $table->bigIncrements('sequence');
            $table->ulid('id')->unique();
            $table->ulid('tenant_id');
            $table->ulid('subscription_id');
            $table->unsignedInteger('prior_revision');
            $table->unsignedInteger('proposed_revision');
            $table->char('scope_digest', 64);
            $table->char('source_manifest_digest', 64);
            $table->unsignedBigInteger('owner_user_id');
            $table->boolean('consented');
            $table->unsignedBigInteger('recorded_at_epoch');
            $table->unsignedBigInteger('expires_at_epoch');
            $table->index(['subscription_id', 'scope_digest', 'sequence'], 'edition_customer_decision_scope');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('central');
        if ($schema->hasTable('edition_transition_customer_decisions')
            && $schema->getConnection()->table('edition_transition_customer_decisions')->exists()) {
            throw new LogicException('Recorded customer decisions must be preserved.');
        }
        $schema->dropIfExists('edition_transition_customer_decisions');
    }
};
