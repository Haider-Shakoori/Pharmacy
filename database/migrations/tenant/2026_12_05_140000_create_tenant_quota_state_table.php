<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $tenant = DB::connection($this->getConnection());
        $tenant->getSchemaBuilder()->create('tenant_quota_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('active_quota_policy')->nullable();
        });

        $tenant->table('tenant_quota_state')->insert(['id' => 1, 'active_quota_policy' => null]);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->getSchemaBuilder()->dropIfExists('tenant_quota_state');
    }
};
