<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection('tenant')->create('tenant_entitlement_successor_receipts', function (Blueprint $table): void {
            $table->ulid('publication_id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('subscription_id');
            $table->unsignedInteger('revision');
            $table->char('plan_digest', 64);
            $table->char('review_digest', 64);
            $table->text('quota_document');
            $table->unique(['subscription_id', 'revision'], 'tesr_subscription_revision_unique');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        if ($schema->hasTable('tenant_entitlement_successor_receipts')
            && $schema->getConnection()->table('tenant_entitlement_successor_receipts')->exists()) {
            throw new LogicException('Populated entitlement release evidence must be preserved.');
        }
        $schema->dropIfExists('tenant_entitlement_successor_receipts');
    }
};
