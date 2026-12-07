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
        Schema::connection($this->getConnection())->table(HostedTenantWriteHoldRehearsal::TABLE, function (Blueprint $table): void {
            $table->ulid('released_confirmation_id')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (! $schema->hasColumn(HostedTenantWriteHoldRehearsal::TABLE, 'released_confirmation_id')) {
            return;
        }

        if ($schema->getConnection()->table(HostedTenantWriteHoldRehearsal::TABLE)->whereNotNull('released_confirmation_id')->exists()) {
            throw new LogicException('A recorded rollout release must be preserved.');
        }

        $schema->table(HostedTenantWriteHoldRehearsal::TABLE, function (Blueprint $table): void {
            $table->dropColumn('released_confirmation_id');
        });
    }
};
