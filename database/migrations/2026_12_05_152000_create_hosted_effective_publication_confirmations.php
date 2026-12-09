<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('hosted_effective_publication_confirmations', function (Blueprint $table): void {
            $table->ulid('subscription_id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('publication_id')->unique();
            $table->ulid('confirmation_id')->unique();
            $table->unsignedInteger('prior_active_revision');
            $table->unsignedInteger('revision');
            $table->char('review_digest', 64);
            $table->json('effective_policy');
        });
    }

    public function down(): void
    {
        $builder = Schema::connection($this->getConnection());
        if (! $builder->hasTable('hosted_effective_publication_confirmations')) {
            return;
        }
        if ($builder->getConnection()->table('hosted_effective_publication_confirmations')->exists()) {
            throw new LogicException('A populated hosted publication confirmation store must be preserved.');
        }

        $builder->drop('hosted_effective_publication_confirmations');
    }
};
