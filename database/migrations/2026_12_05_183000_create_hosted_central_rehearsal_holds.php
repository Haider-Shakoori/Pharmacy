<?php

use App\Services\Subscriptions\HostedCentralWriteHoldRehearsal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create(HostedCentralWriteHoldRehearsal::TABLE, function (Blueprint $table): void {
            $table->ulid('subscription_id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('publication_id');
            $table->char('plan_digest', 64);
        });
    }

    public function down(): void
    {
        $builder = Schema::connection($this->getConnection());
        if (! $builder->hasTable(HostedCentralWriteHoldRehearsal::TABLE)) {
            return;
        }
        if ($builder->getConnection()->table(HostedCentralWriteHoldRehearsal::TABLE)->exists()) {
            throw new LogicException('A recorded central rehearsal hold must be preserved.');
        }

        $builder->drop(HostedCentralWriteHoldRehearsal::TABLE);
    }
};
