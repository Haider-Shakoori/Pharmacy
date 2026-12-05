<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('tenant_entitlement_publication_receipts', function (Blueprint $table): void {
            $table->ulid('publication_id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('subscription_id');
            $table->unsignedInteger('revision');
            $table->char('review_digest', 64);
            $table->string('observed_state', 12);
            // An installed shadow has no effective confirmation ID.
            $table->ulid('confirmation_id')->nullable()->unique();
            // Preserve canonical bytes independently of JSON database formatting.
            $table->text('quota_document');
            $table->unique(['tenant_id', 'subscription_id', 'revision'], 'tepr_subject_revision_unique');
        });
    }

    public function down(): void
    {
        $builder = Schema::connection($this->getConnection());
        if (! $builder->hasTable('tenant_entitlement_publication_receipts')) {
            return;
        }
        if ($builder->getConnection()->table('tenant_entitlement_publication_receipts')->exists()) {
            throw new LogicException('Populated tenant publication receipts must be preserved.');
        }

        $builder->drop('tenant_entitlement_publication_receipts');
    }
};
