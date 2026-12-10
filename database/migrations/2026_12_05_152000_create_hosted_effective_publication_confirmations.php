<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        $builder = Schema::connection($this->getConnection());
        $name = 'hosted_effective_publication_confirmations';

        if (! $builder->hasTable($name)) {
            $builder->create($name, function (Blueprint $table): void {
                $table->ulid('subscription_id')->primary('hepc_subscription_pk');
                $table->ulid('tenant_id');
                $table->ulid('publication_id')->unique('hepc_publication_unique');
                $table->ulid('confirmation_id')->unique('hepc_confirmation_unique');
                $table->unsignedInteger('prior_active_revision');
                $table->unsignedInteger('revision');
                $table->char('review_digest', 64);
                $table->json('effective_policy');
            });

            return;
        }

        // MySQL can retain a table and earlier indexes after a failed ALTER.
        // Repair only a recognizable schema; never drop or rewrite its rows.
        $expected = ['subscription_id', 'tenant_id', 'publication_id', 'confirmation_id', 'prior_active_revision', 'revision', 'review_digest', 'effective_policy'];
        $columns = $builder->getColumns($name);
        $actual = array_column($columns, 'name');
        sort($expected);
        sort($actual);
        if ($actual !== $expected || collect($columns)->contains(fn (array $column): bool => $column['nullable'])) {
            throw new LogicException('Unexpected hosted confirmation schema; manual recovery required.');
        }

        $indexes = collect($builder->getIndexes($name));
        if (! $indexes->contains(fn (array $index): bool => $index['primary'] && $index['columns'] === ['subscription_id'])) {
            throw new LogicException('Unexpected hosted confirmation primary key; manual recovery required.');
        }

        foreach (['publication_id' => 'hepc_publication_unique', 'confirmation_id' => 'hepc_confirmation_unique'] as $column => $indexName) {
            if (! $indexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === [$column])) {
                $builder->table($name, function (Blueprint $table) use ($column, $indexName): void {
                    $table->unique($column, $indexName);
                });
            }
        }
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
