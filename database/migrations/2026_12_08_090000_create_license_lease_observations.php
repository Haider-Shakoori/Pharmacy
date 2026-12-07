<?php

use App\Services\Licensing\LicenseLeaseObservations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create(LicenseLeaseObservations::TABLE, function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->string('tenant_id', 128);
            $table->string('subscription_id', 128);
            $table->string('activation_id', 128);
            $table->string('platform', 16);
            $table->unsignedBigInteger('license_version');
            $table->unsignedBigInteger('entitlement_version');
            $table->unsignedBigInteger('issued_at_epoch');
            $table->unsignedBigInteger('expires_at_epoch');
            $table->unsignedBigInteger('last_verified_at_epoch')->nullable();
            $table->index(['subscription_id', 'tenant_id', 'issued_at_epoch'], 'lease_observation_scope_time');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if ($schema->hasTable(LicenseLeaseObservations::TABLE)
            && $schema->getConnection()->table(LicenseLeaseObservations::TABLE)->exists()) {
            throw new LogicException('Recorded lease observations must be preserved.');
        }

        $schema->dropIfExists(LicenseLeaseObservations::TABLE);
    }
};
