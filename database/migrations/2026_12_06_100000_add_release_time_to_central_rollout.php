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
        Schema::connection($this->getConnection())->table(HostedCentralWriteHoldRehearsal::TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('released_at_epoch')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (! $schema->hasColumn(HostedCentralWriteHoldRehearsal::TABLE, 'released_at_epoch')) {
            return;
        }
        if ($schema->getConnection()->table(HostedCentralWriteHoldRehearsal::TABLE)->whereNotNull('released_at_epoch')->exists()) {
            throw new LogicException('Recorded release times must be preserved.');
        }

        $schema->table(HostedCentralWriteHoldRehearsal::TABLE, function (Blueprint $table): void {
            $table->dropColumn('released_at_epoch');
        });
    }
};
