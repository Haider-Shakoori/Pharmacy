<?php

use App\Services\Subscriptions\HostedTenantWriteHoldRehearsal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create(HostedTenantWriteHoldRehearsal::TABLE, function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('publication_id');
            $table->char('plan_digest', 64);
        });
    }

    public function down(): void
    {
        $builder = Schema::connection($this->getConnection());
        if (! $builder->hasTable(HostedTenantWriteHoldRehearsal::TABLE)) {
            return;
        }
        if ($builder->getConnection()->table(HostedTenantWriteHoldRehearsal::TABLE)->exists()) {
            throw new LogicException('A recorded rehearsal hold must be preserved.');
        }

        $builder->drop(HostedTenantWriteHoldRehearsal::TABLE);
    }
};
