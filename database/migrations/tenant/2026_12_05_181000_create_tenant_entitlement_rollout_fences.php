<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('tenant_entitlement_rollout_fences', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('epoch');
            $table->unsignedInteger('central_epoch');
            $table->ulid('publication_id');
            $table->ulid('tenant_id');
            $table->ulid('subscription_id');
            $table->unsignedInteger('revision');
            $table->char('review_digest', 64);
            $table->char('plan_digest', 64);
            $table->char('quota_digest', 64);
            $table->ulid('approval_reference_id');
            $table->string('approved_utc', 24);
            $table->string('expires_utc', 24);
        });
    }

    public function down(): void
    {
        $builder = Schema::connection($this->getConnection());
        if (! $builder->hasTable('tenant_entitlement_rollout_fences')) {
            return;
        }
        if ($builder->getConnection()->table('tenant_entitlement_rollout_fences')->exists()) {
            throw new LogicException('A reserved tenant rollout fence must be preserved.');
        }

        $builder->drop('tenant_entitlement_rollout_fences');
    }
};
