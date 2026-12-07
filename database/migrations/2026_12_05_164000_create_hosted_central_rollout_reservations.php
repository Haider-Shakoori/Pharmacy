<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('hosted_central_rollout_reservations', function (Blueprint $table): void {
            $table->ulid('subscription_id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('publication_id')->unique();
            $table->char('review_digest', 64);
            $table->char('plan_digest', 64);
            $table->ulid('approval_reference_id');
            $table->unsignedBigInteger('epoch');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if ($schema->hasTable('hosted_central_rollout_reservations')) {
            if ($schema->getConnection()->table('hosted_central_rollout_reservations')->exists()) {
                throw new LogicException('Populated rollout reservations must be retained.');
            }

            $schema->drop('hosted_central_rollout_reservations');
        }
    }
};
