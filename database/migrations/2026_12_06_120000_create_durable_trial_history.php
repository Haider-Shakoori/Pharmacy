<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('central');
        $schema->create('license_trial_history', function (Blueprint $table): void {
            $table->string('tenant_id', 128)->primary();
            $table->string('subscription_id', 128)->nullable();
            $table->unsignedBigInteger('started_epoch');
            $table->unsignedBigInteger('ends_epoch');
        });
        $schema->create('license_trial_evidence', function (Blueprint $table): void {
            $table->string('kind', 32);
            $table->char('digest', 64);
            $table->string('first_tenant_id', 128);
            $table->primary(['kind', 'digest']);
        });
        $schema->create('license_trial_reviews', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 128);
            $table->string('kind', 32);
            $table->char('digest', 64);
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('created_epoch');
            $table->unsignedBigInteger('approved_until')->nullable();
            $table->unique(['tenant_id', 'kind', 'digest']);
            $table->index(['status', 'created_epoch']);
        });
        $schema->create('license_trial_review_audits', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('review_id')->index();
            $table->string('actor_id', 128)->nullable();
            $table->string('action', 24);
            $table->string('reason', 48);
            $table->unsignedBigInteger('recorded_epoch');
        });

        // No cascading foreign keys: removing or reprovisioning a tenant must
        // not silently remove its recorded trial history.
        $db = DB::connection('central');
        $db->table('businesses as b')->leftJoin('subscriptions as s', 's.business_id', '=', 'b.id')
            ->where(function ($query): void {
                $query->whereNotNull('b.trial_used_at')->orWhereNotNull('s.trial_started_at');
            })->select('b.id', 'b.tenant_id', 'b.slug', 'b.trial_used_at', 's.id as subscription_id', 's.trial_started_at', 's.trial_ends_at')
            ->chunkById(200, function ($rows) use ($db): void {
                foreach ($rows as $row) {
                    $start = CarbonImmutable::parse($row->trial_used_at ?? $row->trial_started_at)->getTimestamp();
                    $end = $row->trial_ends_at === null ? $start + 604800 : CarbonImmutable::parse($row->trial_ends_at)->getTimestamp();
                    $db->table('license_trial_history')->insertOrIgnore([
                        'tenant_id' => $row->tenant_id, 'subscription_id' => $row->subscription_id,
                        'started_epoch' => $start, 'ends_epoch' => $end,
                    ]);
                    $db->table('license_trial_evidence')->insertOrIgnore([
                        'kind' => 'registration_alias',
                        'digest' => hash('sha256', "darmaltoon.trial.registration_alias.v1\0".strtolower(trim($row->slug))),
                        'first_tenant_id' => $row->tenant_id,
                    ]);
                }
            }, 'b.id', 'id');
    }

    public function down(): void
    {
        $db = DB::connection('central');
        foreach (['license_trial_history', 'license_trial_evidence', 'license_trial_reviews', 'license_trial_review_audits'] as $table) {
            if ($db->table($table)->exists()) {
                throw new LogicException('Retain durable trial evidence and audit history during rollback.');
            }
        }
        $schema = Schema::connection('central');
        foreach (['license_trial_review_audits', 'license_trial_reviews', 'license_trial_evidence', 'license_trial_history'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
